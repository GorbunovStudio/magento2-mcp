<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Placeholder\PlaceholderFactory;
use Magento\Config\Model\Placeholder\PlaceholderInterface;

/**
 * Whether the deployment configuration sets the turned-off tools list, which makes the database value inert:
 * `config.php` or `env.php`, or an environment variable that Magento's environment config source resolves to the
 * path. The settings checker alone looks up only the upper-case spelling of the variable, while the source accepts
 * any case.
 */
class DisabledToolsPin
{
    private const ENV_PATH = 'default/' . DisabledTools::XML_PATH_DISABLED_TOOLS;

    private PlaceholderInterface $placeholder;

    /**
     * @param SettingChecker $settingChecker
     * @param PlaceholderFactory $placeholderFactory
     */
    public function __construct(
        private readonly SettingChecker $settingChecker,
        PlaceholderFactory $placeholderFactory
    ) {
        $this->placeholder = $placeholderFactory->create(PlaceholderFactory::TYPE_ENVIRONMENT);
    }

    /**
     * @return bool
     */
    public function isPinned(): bool
    {
        if ($this->settingChecker->isReadOnly(DisabledTools::XML_PATH_DISABLED_TOOLS, 'default')) {
            return true;
        }

        // phpcs:ignore Magento2.Security.Superglobal
        foreach (array_keys($_ENV) as $name) {
            if ($this->placeholder->isApplicable((string) $name)
                && $this->placeholder->restore((string) $name) === self::ENV_PATH
            ) {
                return true;
            }
        }

        return false;
    }
}
