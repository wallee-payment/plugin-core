<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\LineItem;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\LineItem\Exception\MissingUniqueIdException;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;

/**
 * LineItemCollection::withUniqueIds() gives every line item a unique ID the API accepts:
 * it rejects a transaction in which two line items share one, and IDs over 200 characters.
 */
class LineItemCollectionUniqueIdsTest extends TestCase
{
    /**
     * @return array<string, array{0: list<string>, 1: list<string>}>
     */
    public static function idCases(): array
    {
        return [
            'already unique' => [['TSHIRT-RED', 'shipping'], ['TSHIRT-RED', 'shipping']],
            'same ID twice' => [['TSHIRT-RED', 'TSHIRT-RED', 'shipping'], ['TSHIRT-RED', 'TSHIRT-RED-2', 'shipping']],
            'same ID three times' => [['a', 'a', 'a'], ['a', 'a-2', 'a-3']],
            'suffix already used by a later line' => [['a', 'a', 'a-2'], ['a', 'a-3', 'a-2']],
            'suffix already used by an earlier line' => [['a-2', 'a', 'a'], ['a-2', 'a', 'a-3']],
            'case differs' => [['TSHIRT-RED', 'tshirt-red'], ['TSHIRT-RED', 'tshirt-red']],
            'surrounding spaces' => [[' a ', 'a'], ['a', 'a-2']],
        ];
    }

    /**
     * @return list<string>
     */
    private static function ids(LineItemCollection $items): array
    {
        return array_map(static fn (LineItem $item): string => $item->uniqueId, $items->all());
    }
    private static function item(string $uniqueId, string $name = 'Item'): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = $uniqueId;
        $item->name = $name;

        return $item;
    }

    public function testAMissingIdIsRefused(): void
    {
        $item = new LineItem();
        $item->name = 'Shipping';

        $this->expectException(MissingUniqueIdException::class);
        $this->expectExceptionMessage("Line item 1 ('Shipping') has no unique ID.");

        (new LineItemCollection($item))->withUniqueIds();
    }

    public function testAnEmptyIdIsRefused(): void
    {
        $this->expectException(MissingUniqueIdException::class);
        $this->expectExceptionMessage("Line item 2 ('Gift') has no unique ID.");

        (new LineItemCollection(self::item('a'), self::item('  ', 'Gift')))->withUniqueIds();
    }

    public function testATooLongIdIsShortened(): void
    {
        $long = str_repeat('é', 250);

        $ids = self::ids((new LineItemCollection(self::item($long), self::item($long)))->withUniqueIds());

        $this->assertSame(str_repeat('é', 200), $ids[0]);
        $this->assertSame(str_repeat('é', 198) . '-2', $ids[1]);
    }

    /**
     * @param list<string> $given
     * @param list<string> $expected
     */
    #[DataProvider('idCases')]
    public function testDuplicateIdsGetASuffix(array $given, array $expected): void
    {
        $items = new LineItemCollection(...array_map(static fn (string $id): LineItem => self::item($id), $given));

        $this->assertSame($expected, self::ids($items->withUniqueIds()));
    }

    public function testTheGivenLineItemsAreNotModified(): void
    {
        $first = self::item('a');
        $second = self::item('a');

        $result = (new LineItemCollection($first, $second))->withUniqueIds();

        $this->assertSame('a', $second->uniqueId);
        $this->assertSame($first, $result->all()[0], 'A line item whose ID is kept is not copied.');
        $this->assertNotSame($second, $result->all()[1]);
    }

    public function testTheSameItemsGetTheSameIdsEveryTime(): void
    {
        $items = new LineItemCollection(self::item('a'), self::item('a'), self::item('b'));

        $this->assertSame(self::ids($items->withUniqueIds()), self::ids($items->withUniqueIds()));
    }
}
