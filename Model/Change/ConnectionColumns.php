<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * The user and connection of the current call, as the columns of a change row.
 */
class ConnectionColumns
{
    /**
     * @param AuthenticatedContextProvider $contextProvider
     * @param ClientRepository $clientRepository
     */
    public function __construct(
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly ClientRepository $clientRepository
    ) {
    }

    /**
     * @return array
     * @phpstan-return array{admin_user_id: int, admin_username: string, oauth_client_id: int|null,
     *     client_name: string|null, token_id: int|null, approval_method: string}
     * @throws LocalizedException
     */
    public function get(): array
    {
        $context = $this->contextProvider->get();
        $clientId = $context->token->getOAuthClientId();
        $clientName = null;
        if ($clientId === null) {
            $clientName = mb_substr('Admin token: ' . $context->token->getName(), 0, 128);
        }
        if ($clientId !== null) {
            try {
                $clientName = $this->clientRepository->getById($clientId)->getName();
            } catch (NoSuchEntityException) {
                $clientId = null;
            }
        }
        return [
            'admin_user_id' => $context->getAdminUserId(),
            'admin_username' => $context->adminUser->getUsername(),
            'oauth_client_id' => $clientId,
            'client_name' => $clientName,
            'token_id' => $context->token->getId(),
            'approval_method' => $context->token->getApprovalMethod()->value,
        ];
    }
}
