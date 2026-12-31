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

use Closure;
use CommonDBTM;
use Glpi\Api\HL\APIException;
use Glpi\Api\HL\ResourceAccessor;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\Schemas;
use Glpi\Api\HL\Search\CursorPagination;
use LogicException;

/**
 * @internal
 */
final class SelectableValuesFinder
{
    public const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    /**
     * @param array<string, mixed> $parameters
     * @throws APIException With the 400, 403 or 404 code
     */
    public static function find(string $schema_name, string $property_name, array $parameters, string $api_version): SelectionPage
    {
        $schema = self::getReadableSchema($schema_name, $api_version);
        $property = $schema['properties'][$property_name] ?? throw self::getNotFoundException();

        $item = getItemForItemtype($schema['x-itemtype'] ?? '');
        if (!$item instanceof CommonDBTM || !($property['x-selectable'] ?? false)) {
            throw self::getNotFoundException('This property is not selectable');
        }

        $items_id = self::getIntegerParameter($parameters, 'id', 1);
        if ($items_id !== null && !$item->getFromDB($items_id)) {
            throw self::getNotFoundException();
        }

        $context = self::createContext(
            $parameters,
            $item,
            $property['x-itemtype'],
            self::getReferenceFields(self::getReadableSchema($property['x-full-schema'] ?? '', $api_version))
        );
        $provider = self::getProvider($property['x-selectable']);
        if (!$provider->isAllowed($context)) {
            $message = "You don't have permission to perform this action.";
            throw new APIException(message: $message, user_message: $message, code: 403);
        }

        return SelectionResolver::resolve($provider->getSource($context), $context);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getReadableSchema(string $schema_name, string $api_version): array
    {
        $schema = Schemas::getInstance(Router::normalizeAPIVersion($api_version))->getSchema($schema_name);

        return isset($schema['properties']) ? ResourceAccessor::applyFieldReadRestrictions($schema) : [];
    }

    /**
     * @param array<string, mixed> $target_schema
     * @return array<string, string> SQL fields keyed by property name
     */
    private static function getReferenceFields(array $target_schema): array
    {
        $fields = [];
        foreach ($target_schema['properties'] ?? [] as $name => $property) {
            $is_reference = $property['x-reference'] ?? false;
            if ($is_reference instanceof Closure ? $is_reference() : $is_reference) {
                $fields[$name] = $property['x-field'] ?? $name;
            }
        }

        return $fields;
    }

    /**
     * @param true|array{provider?: class-string<SelectionProvider>} $selectable
     */
    private static function getProvider(true|array $selectable): SelectionProvider
    {
        $provider_class = $selectable['provider'] ?? DefaultProvider::class;
        if (!is_a($provider_class, SelectionProvider::class, true)) {
            throw new LogicException(sprintf('`%s` is not a valid selection provider.', $provider_class));
        }

        return new $provider_class();
    }

    /**
     * @param array<string, mixed> $parameters
     * @param class-string<CommonDBTM> $target_itemtype
     * @param array<string, string> $reference_fields
     * @throws APIException
     */
    private static function createContext(array $parameters, CommonDBTM $item, string $target_itemtype, array $reference_fields): SelectionContext
    {
        $entity = self::getIntegerParameter($parameters, 'entity', 0) ?? (int) $_SESSION['glpiactive_entity'];

        return new SelectionContext(
            item: $item,
            target_itemtype: $target_itemtype,
            entities_id: $item->isNewItem() ? $entity : max(0, $item->getEntityID()),
            reference_fields: $reference_fields,
            search: self::getStringParameter($parameters, 'search') ?? '',
            excluded_ids: self::getExcludedIds($parameters),
            limit: min(self::getIntegerParameter($parameters, 'limit', 1) ?? self::DEFAULT_LIMIT, self::MAX_LIMIT),
            cursor: self::getCursor($parameters),
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws APIException
     */
    private static function getCursor(array $parameters): ?string
    {
        $cursor = self::getStringParameter($parameters, 'cursor');
        if ($cursor !== null && CursorPagination::decodeCursorToken($cursor)['type'] !== CursorPagination::TYPE_NEXT) {
            throw self::getInvalidParameterException('cursor');
        }

        return $cursor;
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<int>
     * @throws APIException
     */
    private static function getExcludedIds(array $parameters): array
    {
        $ids = $parameters['exclude'] ?? [];
        if (!is_array($ids)) {
            throw self::getInvalidParameterException('exclude');
        }

        return array_map(
            static fn(mixed $id): int => self::toInteger($id, 1) ?? throw self::getInvalidParameterException('exclude'),
            array_values($ids)
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws APIException
     */
    private static function getStringParameter(array $parameters, string $name): ?string
    {
        $value = $parameters[$name] ?? null;
        if ($value !== null && !is_string($value)) {
            throw self::getInvalidParameterException($name);
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws APIException
     */
    private static function getIntegerParameter(array $parameters, string $name, int $minimum): ?int
    {
        $value = $parameters[$name] ?? null;

        return $value === null ? null : (self::toInteger($value, $minimum) ?? throw self::getInvalidParameterException($name));
    }

    private static function toInteger(mixed $value, int $minimum): ?int
    {
        return filter_var($value, FILTER_VALIDATE_INT, [
            'flags' => FILTER_NULL_ON_FAILURE,
            'options' => ['min_range' => $minimum],
        ]);
    }

    private static function getInvalidParameterException(string $name): APIException
    {
        $message = sprintf('Invalid value for the `%s` parameter', $name);

        return new APIException(message: $message, user_message: $message, code: 400);
    }

    private static function getNotFoundException(?string $details = null): APIException
    {
        return new APIException(message: 'Not found', user_message: 'Not found', details: $details, code: 404);
    }
}
