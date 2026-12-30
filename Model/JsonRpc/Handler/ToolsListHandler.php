<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\JsonRpc\Handler;

use Magebit\Mcp\Api\ChangeToolInterface;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Api\UnderlyingAclAwareInterface;
use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\App\PageRegistry;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Change\ChangeFlow;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\JsonRpc\HandlerInterface;
use Magebit\Mcp\Model\JsonRpc\Request;
use Magebit\Mcp\Model\JsonRpc\Response;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\SchemaSanitizer;
use Magebit\Mcp\Model\Tool\ToolAvailability;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magebit\Mcp\Model\Util\ToolDomain;
use Magebit\Mcp\Tool\Change\Decide;

class ToolsListHandler implements HandlerInterface
{
    /**
     * @param ToolRegistryInterface $toolRegistry
     * @param AclChecker $aclChecker
     * @param ModuleConfig $config
     * @param SchemaSanitizer $schemaSanitizer
     * @param LoggerInterface $logger
     * @param ToolDomain $toolDomain
     * @param DisabledTools $disabledTools
     * @param PageRegistry $pageRegistry
     * @param ToolAvailability|null $toolAvailability Optional so existing callers keep working; wired in di.xml
     */
    public function __construct(
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly AclChecker $aclChecker,
        private readonly ModuleConfig $config,
        private readonly SchemaSanitizer $schemaSanitizer,
        private readonly LoggerInterface $logger,
        private readonly ToolDomain $toolDomain,
        private readonly DisabledTools $disabledTools,
        private readonly PageRegistry $pageRegistry,
        private readonly ?ToolAvailability $toolAvailability = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function method(): string
    {
        return 'tools/list';
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request, AuthenticatedContext $context): Response
    {
        $scopes = $context->token->getScopes();
        $writesAllowed = $this->config->isAllowWrites() && $context->token->getAllowWrites();
        $approvalMethod = $context->token->getApprovalMethod();
        $tools = [];
        $decisionTool = null;
        $offersChanges = false;
        $hiddenByUnderlyingAcl = [];
        $unavailable = [];

        foreach ($this->toolRegistry->all() as $tool) {
            if ($this->disabledTools->isDisabled($tool->getName())) {
                continue;
            }
            if ($this->toolAvailability !== null && !$this->toolAvailability->isAvailable($tool)) {
                $unavailable[] = $tool->getName();
                continue;
            }
            $isDecision = $tool->getName() === Decide::TOOL_NAME;
            if (!$isDecision && $scopes !== null && !in_array($tool->getName(), $scopes, true)) {
                continue;
            }
            if ($tool->getWriteMode() === WriteMode::WRITE && !$writesAllowed) {
                continue;
            }
            if (!$this->aclChecker->isAllowed($context->adminUser, $tool->getAclResource())) {
                continue;
            }
            // Mirrors the second gate in ToolsCallHandler: a tool the role cannot
            // invoke must not be advertised, or the client wastes a call on it.
            if ($this->isUnderlyingAclDenied($tool, $context)) {
                $hiddenByUnderlyingAcl[] = $tool->getName();
                continue;
            }

            if ($isDecision) {
                $decisionTool = $tool;
                continue;
            }
            if ($tool instanceof ChangeToolInterface) {
                if (!$this->aclChecker->isAllowed($context->adminUser, Decide::ACL_RESOURCE)) {
                    continue;
                }
                $offersChanges = true;
            }
            $tools[] = $this->describe($tool, $approvalMethod);
        }
        // The tool selection never names it: the page needs it wherever a change can be requested.
        if ($decisionTool !== null && $offersChanges && $approvalMethod === ApprovalMethod::PAGE) {
            $tools[] = $this->describe($decisionTool, $approvalMethod);
        }

        $this->logger->debug(
            sprintf('Emitted tools/list with %d tool(s).', count($tools)),
            [
                'tools' => array_column($tools, 'name'),
                'hidden_by_underlying_acl' => $hiddenByUnderlyingAcl,
                'unavailable' => $unavailable,
            ]
        );

        return Response::success($request->id, ['tools' => $tools]);
    }

    /**
     * @param ToolInterface $tool
     * @param ApprovalMethod $approvalMethod
     * @return array<string, mixed>
     */
    private function describe(ToolInterface $tool, ApprovalMethod $approvalMethod): array
    {
        $schema = $tool->getInputSchema();
        $readOnly = $tool->getWriteMode() === WriteMode::READ;
        $destructive = $tool->getConfirmationRequired();
        $meta = $tool->getName() === Decide::TOOL_NAME ? ['ui' => ['visibility' => ['app']]] : [];
        if ($tool instanceof ChangeToolInterface && $approvalMethod === ApprovalMethod::PAGE) {
            // The assistant's call only saves a request, and a destructive hint could make the client ask twice.
            $readOnly = true;
            $destructive = false;
            $meta = ['ui' => ['resourceUri' => $this->pageRegistry->getUri(PageRegistry::CHANGE_PAGE)]];
            if (isset($schema['properties']) && is_array($schema['properties'])) {
                unset($schema['properties'][ChangeFlow::APPROVED_CHANGE_ID]);
            }
        }
        $displayTitle = $this->toolDomain->prefixTitle($tool->getName(), $tool->getTitle());

        return [
            'name' => str_replace('.', '_', $tool->getName()),
            'title' => $displayTitle,
            'description' => $tool->getDescription(),
            'inputSchema' => $this->schemaSanitizer->sanitizeForClient($tool->getName(), $schema),
            'annotations' => [
                'title' => $displayTitle,
                'readOnlyHint' => $readOnly,
                'destructiveHint' => $destructive,
            ],
        ] + ($meta === [] ? [] : ['_meta' => $meta]);
    }

    /**
     * @param ToolInterface $tool
     * @param AuthenticatedContext $context
     * @return bool
     */
    private function isUnderlyingAclDenied(ToolInterface $tool, AuthenticatedContext $context): bool
    {
        if (!$tool instanceof UnderlyingAclAwareInterface) {
            return false;
        }
        $underlying = $tool->getUnderlyingAclResource();

        return $underlying !== null
            && !$this->aclChecker->isAllowed($context->adminUser, $underlying);
    }
}
