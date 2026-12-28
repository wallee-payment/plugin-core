<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\State;

class StateTest extends TestCase
{
    public function testItMirrorsThePortalSessionStates(): void
    {
        $this->assertSame(
            ['PENDING', 'APPROVED', 'PROCESSING', 'AUTHORIZED', 'FAILED'],
            array_map(static fn (State $state): string => $state->value, State::cases()),
        );
    }

    public function testEachCaseIsBackedByItsOwnName(): void
    {
        foreach (State::cases() as $state) {
            $this->assertSame($state->name, $state->value);
        }
    }

    public function testItParsesAReportedStateValue(): void
    {
        $this->assertSame(State::APPROVED, State::from('APPROVED'));
        $this->assertNull(State::tryFrom('PROCESSED'));
    }

    /**
     * The session phase deliberately has no state machine: no webhook is delivered for a session,
     * so PluginCore never observes a transition and has nothing to validate one against.
     */
    public function testItCarriesNoTransitionLogic(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionEnum(State::class))->getMethods(),
        );

        $this->assertSame([], array_diff($methods, ['cases', 'from', 'tryFrom']));
    }
}
