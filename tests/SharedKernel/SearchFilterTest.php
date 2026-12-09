<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\SharedKernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;

class SearchFilterTest extends TestCase
{
    /**
     * @return array<string, array{string, SearchOperator, string|int|float|bool|\DateTimeInterface|null, string}>
     */
    public static function invalidFilterProvider(): array
    {
        return [
            'IS_NULL with a value' => ['completedOn', SearchOperator::IS_NULL, 'x', 'takes no value'],
            'IS_NOT_NULL with a value' => ['completedOn', SearchOperator::IS_NOT_NULL, 0, 'takes no value'],
            'EQUALS without a value' => ['state', SearchOperator::EQUALS, null, 'needs a value'],
            'GREATER_THAN without a value' => ['createdOn', SearchOperator::GREATER_THAN, null, 'needs a value'],
            'CONTAINS with a number' => ['merchantReference', SearchOperator::CONTAINS, 12, 'needs a string value'],
            'NOT_CONTAINS with a date' => ['merchantReference', SearchOperator::NOT_CONTAINS, new \DateTimeImmutable(), 'needs a string value'],
            'LESS_THAN with a boolean' => ['amount', SearchOperator::LESS_THAN, true, 'cannot compare a boolean'],
            'empty field' => [' ', SearchOperator::EQUALS, 'x', 'needs a field name'],
        ];
    }

    public function testAcceptsTheOperatorsWithTheirValues(): void
    {
        $since = new \DateTimeImmutable('2026-09-03T00:00:00Z');

        $this->assertSame($since, (new SearchFilter('createdOn', SearchOperator::GREATER_THAN, $since))->value);
        $this->assertNull((new SearchFilter('completedOn', SearchOperator::IS_NULL))->value);
        $this->assertSame('ORDER', (new SearchFilter('merchantReference', SearchOperator::CONTAINS, 'ORDER'))->value);
        $this->assertFalse((new SearchFilter('autoConfirmationEnabled', SearchOperator::NOT_EQUALS, false))->value);
    }

    #[DataProvider('invalidFilterProvider')]
    public function testRejectsAValueThatDoesNotSuitTheOperator(string $field, SearchOperator $operator, string|int|float|bool|\DateTimeInterface|null $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new SearchFilter($field, $operator, $value);
    }
}
