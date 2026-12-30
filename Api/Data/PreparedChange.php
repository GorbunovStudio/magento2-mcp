<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api\Data;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Validation\ValidationException;

/**
 * What a change tool made of its arguments: the validated change, or the reasons it is refused.
 */
class PreparedChange
{
    /**
     * @param string $entityType Key of the registered {@see \Magebit\Mcp\Api\ChangeHandlerInterface}.
     * @param int $entityId
     * @param array $payload Everything the outcome depends on.
     * @phpstan-param array<string, mixed> $payload
     * @param int|null $revertsChangeId Set only by `change.revert`.
     * @param string[] $errors
     * @phpstan-param list<string> $errors
     */
    public function __construct(
        public readonly string $entityType,
        public readonly int $entityId,
        public readonly array $payload,
        public readonly ?int $revertsChangeId = null,
        public readonly array $errors = []
    ) {
    }

    /**
     * @param string ...$errors
     * @return self
     */
    // phpcs:ignore Magento2.Functions.StaticFunction
    public static function invalid(string ...$errors): self
    {
        return new self('', 0, [], null, array_values($errors));
    }

    /**
     * @param InputException|ValidationException $exception
     * @return self Invalid with each of Magento's reasons.
     */
    // phpcs:ignore Magento2.Functions.StaticFunction
    public static function refusedBy(InputException|ValidationException $exception): self
    {
        $errors = [];
        foreach ($exception->getErrors() as $error) {
            $errors[] = $error->getMessage();
        }

        return self::invalid(...($errors ?: [$exception->getMessage()]));
    }
}
