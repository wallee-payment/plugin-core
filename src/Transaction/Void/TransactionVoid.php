<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Void;

use Wallee\PluginCore\Charge\Attempt\Label;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * Domain object representing a Transaction Void.
 *
 * This is a pure PHP object with no SDK dependencies.
 */
class TransactionVoid
{
    use JsonStringableTrait;

    /**
     * @var LocalizedString|null The localized failure reason from the API.
     */
    public ?LocalizedString $failureReason = null;

    /**
     * @var int The void ID.
     */
    public int $id;

    /**
     * @var list<Label> The labels reported for this void, in the order the
     *      API returned them.
     */
    public array $labels = [];

    /**
     * @var int The ID of the voided transaction.
     */
    public int $linkedTransactionId;

    /**
     * @var State The void state.
     */
    public State $state;
}
