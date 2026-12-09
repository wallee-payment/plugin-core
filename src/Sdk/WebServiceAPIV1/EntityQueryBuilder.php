<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV1;

use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\Sdk\Model\CriteriaOperator as SdkCriteriaOperator;
use Wallee\Sdk\Model\EntityQuery as SdkEntityQuery;
use Wallee\Sdk\Model\EntityQueryFilter as SdkEntityQueryFilter;
use Wallee\Sdk\Model\EntityQueryFilterType as SdkEntityQueryFilterType;
use Wallee\Sdk\Model\EntityQueryOrderBy as SdkEntityQueryOrderBy;
use Wallee\Sdk\Model\EntityQueryOrderByType as SdkEntityQueryOrderByType;

/**
 * Builds the SDK search query from a search criteria's limit, sorting and filters.
 */
final class EntityQueryBuilder
{
    /**
     * @param array<array-key, string|int|float|bool|SearchFilter|null> $filters `'field' => value` entries
     *        (equality) and SearchFilter entries, all AND-ed.
     * @throws \InvalidArgumentException If an entry is neither keyed by a field name nor a SearchFilter.
     */
    public static function build(?int $limit, ?string $sortField, ?string $sortOrder, array $filters): SdkEntityQuery
    {
        $query = new SdkEntityQuery();

        if ($limit !== null) {
            $query->setNumberOfEntities($limit);
        }

        if ($sortField !== null) {
            $orderBy = new SdkEntityQueryOrderBy();
            $orderBy->setFieldName($sortField);
            $orderBy->setSorting(
                strtoupper($sortOrder ?? 'DESC') === 'ASC'
                    ? SdkEntityQueryOrderByType::ASC
                    : SdkEntityQueryOrderByType::DESC,
            );
            $query->setOrderBys([$orderBy]);
        }

        $leaves = [];
        foreach ($filters as $key => $entry) {
            if ($entry instanceof SearchFilter) {
                $leaves[] = self::leaf($entry->field, $entry->operator, $entry->value);
                continue;
            }
            if (!is_string($key)) {
                throw new \InvalidArgumentException(
                    "Search filter #{$key} is neither a SearchFilter nor keyed by a field name.",
                );
            }
            $leaves[] = self::leaf($key, SearchOperator::EQUALS, $entry);
        }

        if (count($leaves) === 1) {
            $query->setFilter($leaves[0]);
        } elseif (count($leaves) > 1) {
            $root = new SdkEntityQueryFilter();
            $root->setType(SdkEntityQueryFilterType::_AND);
            $root->setChildren($leaves);
            $query->setFilter($root);
        }

        return $query;
    }

    private static function leaf(string $field, SearchOperator $operator, string|int|float|bool|\DateTimeInterface|null $value): SdkEntityQueryFilter
    {
        $leaf = new SdkEntityQueryFilter();
        $leaf->setType(SdkEntityQueryFilterType::LEAF);
        $leaf->setFieldName($field);
        $leaf->setOperator(self::operator($operator));
        if ($operator->takesValue()) {
            $sent = $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : $value;
            $leaf->setValue($sent); // @phpstan-ignore argument.type (the SDK types the value as object but sends scalars as they are)
        }

        return $leaf;
    }

    private static function operator(SearchOperator $operator): string
    {
        return match ($operator) {
            SearchOperator::EQUALS => SdkCriteriaOperator::EQUALS,
            SearchOperator::EQUALS_IGNORE_CASE => SdkCriteriaOperator::EQUALS_IGNORE_CASE,
            SearchOperator::NOT_EQUALS => SdkCriteriaOperator::NOT_EQUALS,
            SearchOperator::NOT_EQUALS_IGNORE_CASE => SdkCriteriaOperator::NOT_EQUALS_IGNORE_CASE,
            SearchOperator::GREATER_THAN => SdkCriteriaOperator::GREATER_THAN,
            SearchOperator::GREATER_THAN_OR_EQUAL => SdkCriteriaOperator::GREATER_THAN_OR_EQUAL,
            SearchOperator::LESS_THAN => SdkCriteriaOperator::LESS_THAN,
            SearchOperator::LESS_THAN_OR_EQUAL => SdkCriteriaOperator::LESS_THAN_OR_EQUAL,
            SearchOperator::CONTAINS => SdkCriteriaOperator::CONTAINS,
            SearchOperator::NOT_CONTAINS => SdkCriteriaOperator::NOT_CONTAINS,
            SearchOperator::IS_NULL => SdkCriteriaOperator::IS_NULL,
            SearchOperator::IS_NOT_NULL => SdkCriteriaOperator::IS_NOT_NULL,
        };
    }
}
