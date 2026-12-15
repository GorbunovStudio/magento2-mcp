<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Controller\Adminhtml\Token;

use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Model\Adminhtml\ConnectionStatus;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Throwable;

/**
 * POST `magebit_mcp/token/revoke/id/<n>` — stamps `revoked_at`. Confirms only a connection this action ended: a row
 * that was already revoked (renewed by a refresh, or revoked meanwhile) is reported, not confirmed. A user without
 * the MCP Connections permission revokes only their own connections.
 */
class Revoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magebit_Mcp::mcp_oauth_authorize';

    /**
     * @param Context $context
     * @param TokenRepository $tokenRepository
     * @param ConnectionOwnerGuard $ownerGuard
     * @param ConnectionStatus $connectionStatus
     */
    public function __construct(
        Context $context,
        private readonly TokenRepository $tokenRepository,
        private readonly ConnectionOwnerGuard $ownerGuard,
        private readonly ConnectionStatus $connectionStatus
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

        $raw = $this->getRequest()->getParam('id');
        if (!is_scalar($raw) || (int) $raw === 0) {
            $this->messageManager->addErrorMessage((string) __('Missing or invalid token id.'));
            return $redirect->setPath('*/*/index');
        }
        $id = (int) $raw;

        try {
            $token = $this->tokenRepository->getById($id);
            $ownUserId = $this->ownerGuard->ownOnlyUserId();
            if ($ownUserId !== null && $token->getAdminUserId() !== $ownUserId) {
                throw new NoSuchEntityException(__('Connection #%1 not found.', $id));
            }
            if ($token->isRevoked()) {
                $this->messageManager->addErrorMessage((string) __(
                    'Connection #%1 was renewed or revoked after the list was loaded. Reload the list and revoke'
                    . ' the connection\'s current entry.',
                    $id
                ));
                return $redirect->setPath('*/*/index');
            }
            if ($this->connectionStatus->isEnded($token)) {
                $this->messageManager->addErrorMessage((string) __(
                    'Connection #%1 has already expired and cannot be used. Nothing was revoked.',
                    $id
                ));
                return $redirect->setPath('*/*/index');
            }
            $token = $this->tokenRepository->revoke($id);
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(
                (string) __('Connection #%1 not found.', $id)
            );
            return $redirect->setPath('*/*/index');
        } catch (Throwable $e) {
            $this->messageManager->addErrorMessage(
                (string) __('Failed to revoke connection #%1: %2', $id, $e->getMessage())
            );
            return $redirect->setPath('*/*/index');
        }

        $this->messageManager->addSuccessMessage(
            (string) __('Connection "%1" revoked.', $token->getName())
        );
        return $redirect->setPath('*/*/index');
    }
}
