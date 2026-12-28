<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout\Contract;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\SessionPersistenceInterface;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;

/**
 * The behaviour every {@see SessionPersistenceInterface} implementation must exhibit.
 *
 * The port's docblock makes promises that no signature can enforce: that the write is durable
 * before `persist()` returns, that an unknown UUID is reported rather than thrown, that
 * `linkTransaction()` forgives being called twice or against a session it has never seen. Each of
 * those is a rule whose violation surfaces only in production — a shipping callback rejected as an
 * attack, 5xx alarms raised by ordinary bot traffic, a checkout aborted after the customer has
 * already paid.
 *
 * So the rules are encoded here instead, once, against the interface rather than any one adapter.
 * A shop plugin runs the suite against its own adapter by extending this class and returning that
 * adapter from the two factories below.
 */
abstract class SessionPersistenceContractTestCase extends TestCase
{
    use SilencesAdapterOutput;

    private const UNKNOWN_UUID = '9f8c1d2e-3a4b-4c5d-8e6f-7a8b9c0d1e2f';

    /**
     * Returns the adapter under test, backed by empty storage.
     *
     * Called once per test. Storage must be isolated per call, or tests will observe each other's
     * sessions.
     */
    abstract protected function createAdapter(): SessionPersistenceInterface;

    /**
     * Returns a second adapter reading the same storage as the one {@see createAdapter()} returned.
     *
     * This is what makes the durability rule testable: an adapter that queues its writes, or
     * flushes them when the request ends, still satisfies every other test in this suite while
     * being broken in the one way that matters. An in-memory implementation shared across a
     * request may legitimately return the same instance here.
     */
    abstract protected function createAdapterOnSameStorage(): SessionPersistenceInterface;

    public function testAPersistedUuidResolvesBackToItsSession(): void
    {
        $adapter = $this->createAdapter();
        $uuid = SessionUuid::generate();

        $this->withoutOutput(static fn () => $adapter->persist($uuid, 4711));

        $this->assertSame(4711, $this->withoutOutput(static fn () => $adapter->findSessionId($uuid)));
    }

    /**
     * The callback route is public and bots find it. Reporting unrecognised traffic as null lets
     * PluginCore answer it with a 4xx; throwing would turn background noise into 5xx alarms.
     */
    public function testAnUnknownUuidIsReportedAsNullRatherThanThrown(): void
    {
        $adapter = $this->createAdapter();

        $resolved = $this->withoutOutput(
            static fn () => $adapter->findSessionId(SessionUuid::fromString(self::UNKNOWN_UUID)),
        );

        $this->assertNull($resolved);
    }

    /**
     * A lookup that ignores the UUID and returns "the" stored session would pass the round-trip
     * test above while handing every callback the wrong cart.
     */
    public function testSessionsStoredAlongsideEachOtherStayDistinct(): void
    {
        $adapter = $this->createAdapter();
        $first = SessionUuid::generate();
        $second = SessionUuid::generate();

        $this->withoutOutput(static function () use ($adapter, $first, $second): void {
            $adapter->persist($first, 100);
            $adapter->persist($second, 200);
        });

        $this->assertSame(100, $this->withoutOutput(static fn () => $adapter->findSessionId($first)));
        $this->assertSame(200, $this->withoutOutput(static fn () => $adapter->findSessionId($second)));
    }

    /**
     * The widget can fire a shipping callback the moment it loads, and that callback arrives in a
     * different request than the one that created the session. A mapping that is not durable by
     * the time `persist()` returns leaves a window in which a legitimate callback is
     * indistinguishable from an attack — and is rejected, so the customer sees a wallet sheet with
     * no delivery options.
     */
    public function testThePersistedMappingIsVisibleToASecondReaderImmediately(): void
    {
        $adapter = $this->createAdapter();
        $uuid = SessionUuid::generate();

        $this->withoutOutput(static fn () => $adapter->persist($uuid, 8899));

        $reader = $this->createAdapterOnSameStorage();

        $this->assertSame(8899, $this->withoutOutput(static fn () => $reader->findSessionId($uuid)));
    }

    public function testLinkingATransactionToAKnownSessionKeepsTheMappingIntact(): void
    {
        $adapter = $this->createAdapter();
        $uuid = SessionUuid::generate();

        $this->withoutOutput(static function () use ($adapter, $uuid): void {
            $adapter->persist($uuid, 4711);
            $adapter->linkTransaction(4711, 55001);
        });

        $this->assertSame(4711, $this->withoutOutput(static fn () => $adapter->findSessionId($uuid)));
    }

    /**
     * By the time this runs the customer has paid, so a repeat — a retried webhook, a refreshed
     * return page — must not be able to fail. The assertion is deliberately shallow: the port
     * exposes no way to read the link back, so "idempotent" is observable only as "does not
     * throw, and does not destroy the mapping".
     */
    public function testLinkingTheSameTransactionTwiceIsIdempotent(): void
    {
        $adapter = $this->createAdapter();
        $uuid = SessionUuid::generate();

        $this->withoutOutput(static function () use ($adapter, $uuid): void {
            $adapter->persist($uuid, 4711);
            $adapter->linkTransaction(4711, 55001);
            $adapter->linkTransaction(4711, 55001);
        });

        $this->assertSame(4711, $this->withoutOutput(static fn () => $adapter->findSessionId($uuid)));
    }

    /**
     * The order is resolved from the merchant reference the transaction carries, not from this
     * link, so a session this adapter never stored is nothing to fail over. An implementation that
     * throws here would abort a checkout that has already been paid for.
     */
    public function testLinkingAgainstAnUnknownSessionIsForgiven(): void
    {
        $adapter = $this->createAdapter();
        $uuid = SessionUuid::generate();

        $this->withoutOutput(static function () use ($adapter, $uuid): void {
            $adapter->persist($uuid, 4711);
            $adapter->linkTransaction(123456, 55001);
        });

        $this->assertSame(
            4711,
            $this->withoutOutput(static fn () => $adapter->findSessionId($uuid)),
            'Linking against an unknown session must neither throw nor disturb the sessions that are known.',
        );
    }
}
