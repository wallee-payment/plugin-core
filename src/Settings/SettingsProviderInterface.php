<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Settings;

use Wallee\PluginCore\LineItem\RoundingStrategy;

/**
 * Interface for providing configuration settings needed by plugin-core.
 * This must be implemented by the client plugin.
 */
interface SettingsProviderInterface
{
    public function getSpaceId(): ?int;
    public function getUserId(): ?int;
    public function getApiKey(): ?string;

    /**
     * Gets the configured log level (e.g., 'INFO' or 'DEBUG').
     */
    public function getLogLevel(): ?string;

    /**
     * Should PluginCore automatically add a small adjustment line item
     * if the totals don't match? (Default: true)
     */
    public function getLineItemConsistencyEnabled(): ?bool;

    /**
     * The largest gap between the line items and the expected total that the
     * adjustment line may balance, in minor units of the transaction's currency
     * (cents for EUR, yen for JPY, fils for BHD). A larger gap aborts the checkout.
     * Return null for the default of 10 (0.10 EUR, 10 JPY, 0.010 BHD).
     */
    public function getLineItemConsistencyMaxMinorUnits(): ?int;

    /**
     * The rounding strategy code (e.g., 'BY_LINE_ITEM' or 'BY_TOTAL').
     */
    public function getLineItemRoundingStrategy(): ?RoundingStrategy;

    public function getIntegrationMode(): IntegrationMode;

    /**
     * Returns the API Base URL.
     * Implementations should return null to use the default Wallee production URL.
     *
     * @return string|null
     */
    public function getBaseUrl(): ?string;
}
