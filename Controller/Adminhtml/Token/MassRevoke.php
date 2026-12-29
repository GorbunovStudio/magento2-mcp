<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Controller\Adminhtml\Token;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Model\Adminhtml\ConnectionStatus;
use Magebit\Mcp\Model\ResourceModel\Token\CollectionFactory;
use Magebit\Mcp\Model\Token;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Ui\Component\MassAction\Filter;
use Throwable;

/**
 * Bulk variant of {@see Revoke}: rows that were already revoked are left out of the count and reported once, and a
 * user without the MCP Connections permission revokes only their own connections.
 */
class MassRevoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magebit_Mcp::mcp_oauth_authorize';

    /**
     * @param Context $context
     * @param Filter $filter
     * @param CollectionFactory $collectionFactory
     * @param TokenRepository $tokenRepository
     * @param ConnectionOwnerGuard $ownerGuard
     * @param ConnectionStatus $connectionStatus
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly TokenRepository $tokenRepository,
        private readonly ConnectionOwnerGuard $ownerGuard,
        private readonly ConnectionStatus $connectionStatus,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * @return Redirect
     */
    public function execute(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        $ownUserId = $this->ownerGuard->ownOnlyUserId();
        try {
            $collection = $this->collectionFactory->create();
            if ($ownUserId !== null) {
                $collection->addFieldToFilter('admin_user_id', ['eq' => $ownUserId]);
            }
            $collection = $this->filter->getCollection($collection);
        } catch (Throwable $e) {
            $this->messageManager->addErrorMessage((string) __('Invalid selection filter.'));
            return $redirect->setPath('*/*/index');
        }

        $revoked = 0;
        $skipped = 0;
        $expired = 0;
        $failed = 0;
        foreach ($collection->getItems() as $token) {
            if (!$token instanceof Token) {
                continue;
            }
            $id = $token->getId();
            if ($id === null) {
                continue;
            }
            if ($token->isRevoked()) {
                $skipped++;
                continue;
            }
            if ($this->connectionStatus->isEnded($token)) {
                $expired++;
                continue;
            }
            try {
                $this->tokenRepository->revoke($id);
                $revoked++;
            } catch (Throwable $e) {
                $failed++;
                $this->logger->error('Mass revoke of an MCP connection failed.', [
                    'token_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($revoked === 0) {
            $this->messageManager->addNoticeMessage((string) __('No connections were revoked.'));
        } else {
            $this->messageManager->addSuccessMessage(
                (string) __('Revoked %1 connection(s).', $revoked)
            );
        }

        if ($failed > 0) {
            $this->messageManager->addWarningMessage((string) __(
                '%1 connection(s) could not be revoked. Try again, and check the MCP log if it keeps failing.',
                $failed
            ));
        }

        if ($ownUserId !== null && $this->isFilteredSelectAll()) {
            $this->messageManager->addNoticeMessage((string) __(
                'Renewed connections may have moved outside your filters. Clear the filters and revoke any current'
                . ' entries you still want to end.'
            ));
        }

        if ($skipped > 0) {
            $this->messageManager->addNoticeMessage((string) __(
                'Some selected connections were renewed or already revoked after the list was loaded. Reload the'
                . ' list and revoke their current entries.'
            ));
        }

        if ($expired > 0) {
            $this->messageManager->addNoticeMessage((string) __(
                'Some selected connections had already expired and could not be revoked.'
            ));
        }

        return $redirect->setPath('*/*/index');
    }

    /**
     * Whether the request is a "Select All" (it posts `excluded`) with grid filters applied.
     *
     * @return bool
     */
    private function isFilteredSelectAll(): bool
    {
        $request = $this->getRequest();
        $filters = $request->getParam('filters');
        return $request->getParam('excluded') !== null
            && is_array($filters)
            && array_diff(array_keys($filters), ['placeholder']) !== [];
    }
}
