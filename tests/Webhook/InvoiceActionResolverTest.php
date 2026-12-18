<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Webhook\Enum\InvoiceAction;
use Wallee\PluginCore\Webhook\InvoiceActionResolver;

class InvoiceActionResolverTest extends TestCase
{
    private InvoiceActionResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new InvoiceActionResolver();
    }

    /**
     * @return array<string, array{0: InvoiceState, 1: InvoiceAction}>
     */
    public static function stateProvider(): array
    {
        return [
            'PAID marks the order paid' => [InvoiceState::PAID, InvoiceAction::MARK_PAID],
            'NOT_APPLICABLE marks the order paid' => [InvoiceState::NOT_APPLICABLE, InvoiceAction::MARK_PAID],
            'DERECOGNIZED marks the order unpaid' => [InvoiceState::DERECOGNIZED, InvoiceAction::MARK_UNPAID],
            'CREATE is ignored' => [InvoiceState::CREATE, InvoiceAction::IGNORE],
            'OPEN is ignored' => [InvoiceState::OPEN, InvoiceAction::IGNORE],
            'OVERDUE is ignored' => [InvoiceState::OVERDUE, InvoiceAction::IGNORE],
            'CANCELED is ignored' => [InvoiceState::CANCELED, InvoiceAction::IGNORE],
        ];
    }

    public function testEveryInvoiceStateCaseIsCoveredByTheProvider(): void
    {
        $providedStates = array_map(
            static fn (array $case): InvoiceState => $case[0],
            self::stateProvider(),
        );

        $this->assertCount(count(InvoiceState::cases()), $providedStates);

        foreach (InvoiceState::cases() as $case) {
            $this->assertContains($case, $providedStates, "State {$case->value} is missing from the test provider.");
        }
    }

    #[DataProvider('stateProvider')]
    public function testResolve(InvoiceState $state, InvoiceAction $expected): void
    {
        $this->assertSame($expected, $this->resolver->resolve($state));
    }
}
