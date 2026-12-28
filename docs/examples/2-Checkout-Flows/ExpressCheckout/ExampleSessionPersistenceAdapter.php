<?php

namespace Wallee\PluginCore\Examples\ExpressCheckout;

use Wallee\PluginCore\ExpressCheckout\SessionPersistenceInterface;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * A minimal SessionPersistenceInterface adapter, backed by a JSON file.
 *
 * A real shop replaces the file with a table. What is worth copying is not the storage —
 * it is the three behaviours below, each of which has a way of going wrong quietly.
 */
class ExampleSessionPersistenceAdapter implements SessionPersistenceInterface
{
    private string $file;

    public function __construct(?string $filePath = null)
    {
        $this->file = $filePath ?? getcwd() . '/express-checkout-sessions.json';
    }

    /**
     * Store the correlation, right now.
     *
     * Note what this method does NOT do: it does not generate the UUID. PluginCore minted it
     * from a CSPRNG before calling, and the widget can trigger a shipping callback the moment
     * it loads. So the write has to be durable before this returns — no queue, no "flush at
     * end of request". A callback arriving before the row exists is rejected as unknown, and
     * the customer sees a wallet sheet with no delivery options.
     */
    public function persist(SessionUuid $sessionUuid, int $sessionId): void
    {
        $sessions = $this->load();

        // The UUID is the lookup key. In a table, index this column: every shipping callback
        // and every return from the wallet reads it.
        $sessions[$sessionUuid->value] = [
            'sessionId' => $sessionId,
            'transactionId' => null,
        ];

        $this->save($sessions);

        echo "[PERSISTENCE] Stored session {$sessionId} under UUID {$sessionUuid->value}.\n";
    }

    /**
     * Resolve an inbound UUID, or report that this shop never issued it.
     *
     * An unknown UUID is normal traffic, not a failure: this route is public, and bots find it.
     * Returning null lets PluginCore raise SessionNotFoundException, which the controller turns
     * into a 4xx. Throwing here instead would produce 5xx alarms for bot noise.
     */
    public function findSessionId(SessionUuid $sessionUuid): ?int
    {
        $sessions = $this->load();

        return $sessions[$sessionUuid->value]['sessionId'] ?? null;
    }

    /**
     * Record the transaction the session produced.
     *
     * This runs after the customer has paid, so it must not be able to break the checkout.
     * It is also allowed to run twice, or never — the order is found by its merchant reference
     * either way, and this link is for support and reconciliation. Keep it idempotent and
     * forgiving, exactly as below.
     */
    public function linkTransaction(int $sessionId, int $transactionId): void
    {
        $sessions = $this->load();

        foreach ($sessions as $uuid => $row) {
            if ($row['sessionId'] === $sessionId) {
                $sessions[$uuid]['transactionId'] = $transactionId;
                $this->save($sessions);

                echo "[PERSISTENCE] Linked transaction {$transactionId} to session {$sessionId}.\n";
                return;
            }
        }

        // Nothing to link is not an error. Log it and move on; the webhook still resolves the
        // order through the merchant reference.
        echo "[PERSISTENCE] No stored session {$sessionId} to link transaction {$transactionId} to.\n";
    }

    /**
     * @return array<string, array{sessionId: int, transactionId: int|null}>
     */
    private function load(): array
    {
        if (!file_exists($this->file)) {
            return [];
        }

        return json_decode(file_get_contents($this->file), true) ?? [];
    }

    /**
     * @param array<string, array{sessionId: int, transactionId: int|null}> $sessions
     */
    private function save(array $sessions): void
    {
        file_put_contents($this->file, json_encode($sessions, JSON_PRETTY_PRINT));
    }
}
