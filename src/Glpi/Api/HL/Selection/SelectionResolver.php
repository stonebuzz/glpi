<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace Glpi\Api\HL\Selection;

use DBConnection;
use DBmysql;
use DropdownTranslation;
use Entity;
use Glpi\Api\HL\APIException;
use Glpi\Api\HL\Search\CursorPagination;
use Search;
use Session;

/**
 * @internal
 */
final class SelectionResolver
{
    private const TRANSLATION_ALIAS = 'label_translation';
    private const ENTITY_ALIAS = 'value_entity';
    private const REFERENCE_PREFIX = 'reference_';

    /**
     * @throws APIException
     */
    public static function resolve(SelectionSource $source, SelectionContext $context): SelectionPage
    {
        $db = DBConnection::getReadConnection();
        $table = $source->itemtype::getTable();
        $is_translated = Session::haveTranslations($source->itemtype, $source->label_field);
        $search_fields = [
            "$table.{$source->label_field}",
            ...($is_translated ? [self::TRANSLATION_ALIAS . '.value'] : []),
            ...array_map(static fn(string $field): string => "$table.$field", array_values($context->reference_fields)),
        ];

        $criteria = [
            'SELECT'   => [
                "$table.id",
                "$table.{$source->label_field} AS label",
                ...($is_translated ? [self::TRANSLATION_ALIAS . '.value AS translated_label'] : []),
                ...($source->has_entity ? [
                    self::ENTITY_ALIAS . '.id AS entity_id',
                    self::ENTITY_ALIAS . '.name AS entity_name',
                    self::ENTITY_ALIAS . '.completename AS entity_completename',
                ] : []),
                ...array_map(
                    static fn(string $name, string $field): string => "$table.$field AS " . self::REFERENCE_PREFIX . $name,
                    array_keys($context->reference_fields),
                    array_values($context->reference_fields)
                ),
            ],
            'DISTINCT' => true,
            'FROM'     => $table,
            'WHERE'    => [
                ...$source->criteria,
                ...self::getSearchCriteria($context->search, $search_fields),
                ...self::getExclusionCriteria($context->excluded_ids, $table),
                ...self::getCursorCriteria($context->cursor, $source, $db),
            ],
            'ORDER'    => array_map(
                static fn(string $field, string $direction): string => "$table.$field $direction",
                array_keys(self::getSortOrder($source)),
                self::getSortOrder($source)
            ),
            // One more row than requested, to know if there is another page
            'LIMIT'    => $context->limit + 1,
        ];

        $left_joins = [
            ...$source->left_joins,
            ...($is_translated ? self::getTranslationJoin($source) : []),
            ...($source->has_entity ? self::getEntityJoin($source) : []),
        ];
        if ($left_joins !== []) {
            $criteria['LEFT JOIN'] = $left_joins;
        }

        /** @var list<array{id: int, label: string|null, ...<string, mixed>}> $rows */
        $rows = array_values(iterator_to_array($db->request($criteria), false));
        $page_rows = array_slice($rows, 0, $context->limit);

        return new SelectionPage(
            values: array_map(
                static fn(array $row): array => [
                    'type'  => $source->itemtype,
                    'id'    => (int) $row['id'],
                    'label' => (string) (($row['translated_label'] ?? '') !== '' ? $row['translated_label'] : $row['label']),
                    ...self::getReferenceValues($row, $context),
                    ...(isset($row['entity_id']) ? ['entity' => [
                        'id'           => (int) $row['entity_id'],
                        'name'         => (string) ($row['entity_name'] ?? ''),
                        'completename' => (string) ($row['entity_completename'] ?? ''),
                    ]] : []),
                ],
                $page_rows
            ),
            next_cursor: count($rows) > $context->limit ? self::getNextCursor($page_rows[$context->limit - 1], $source) : null
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function getReferenceValues(array $row, SelectionContext $context): array
    {
        $names = array_keys($context->reference_fields);

        return array_combine(
            $names,
            array_map(static fn(string $name): mixed => $row[self::REFERENCE_PREFIX . $name], $names)
        );
    }

    /**
     * @return array<string, 'ASC'>
     */
    private static function getSortOrder(SelectionSource $source): array
    {
        return [$source->label_field => 'ASC', 'id' => 'ASC'];
    }

    /**
     * @param list<string> $fields
     * @return list<array<string, mixed>>
     */
    private static function getSearchCriteria(string $search, array $fields): array
    {
        if ($search === '') {
            return [];
        }

        return [['OR' => array_fill_keys($fields, ['LIKE', Search::makeTextSearchValue($search)])]];
    }

    /**
     * @param list<int> $excluded_ids
     * @return list<array<string, mixed>>
     */
    private static function getExclusionCriteria(array $excluded_ids, string $table): array
    {
        return $excluded_ids === [] ? [] : [['NOT' => ["$table.id" => $excluded_ids]]];
    }

    /**
     * @return list<mixed>
     * @throws APIException
     */
    private static function getCursorCriteria(?string $cursor, SelectionSource $source, DBmysql $db): array
    {
        if ($cursor === null) {
            return [];
        }

        return array_values(CursorPagination::getCriteriaForSortOrder(
            CursorPagination::decodeCursorToken($cursor),
            self::getSortOrder($source),
            static fn(string $field): string => $source->itemtype::getTableField($field),
            $db
        ));
    }

    /**
     * @param array{id: int, label: string|null} $row
     */
    private static function getNextCursor(array $row, SelectionSource $source): string
    {
        return CursorPagination::generateCursorToken(
            CursorPagination::TYPE_NEXT,
            [$source->label_field => $row['label'], 'id' => $row['id']],
            self::getSortOrder($source)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function getTranslationJoin(SelectionSource $source): array
    {
        return [
            DropdownTranslation::getTable() . ' AS ' . self::TRANSLATION_ALIAS => [
                'ON' => [
                    self::TRANSLATION_ALIAS     => 'items_id',
                    $source->itemtype::getTable() => 'id',
                    [
                        'AND' => [
                            self::TRANSLATION_ALIAS . '.itemtype' => $source->itemtype,
                            self::TRANSLATION_ALIAS . '.language' => $_SESSION['glpilanguage'],
                            self::TRANSLATION_ALIAS . '.field'    => $source->label_field,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function getEntityJoin(SelectionSource $source): array
    {
        return [
            Entity::getTable() . ' AS ' . self::ENTITY_ALIAS => [
                'ON' => [
                    self::ENTITY_ALIAS            => 'id',
                    $source->itemtype::getTable() => Entity::getForeignKeyField(),
                ],
            ],
        ];
    }
}
