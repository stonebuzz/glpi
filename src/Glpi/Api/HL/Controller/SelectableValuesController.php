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

namespace Glpi\Api\HL\Controller;

use Closure;
use CommonDBTM;
use Glpi\Api\HL\APIException;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\ResourceAccessor;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\RouteVersion;
use Glpi\Api\HL\Schemas;
use Glpi\Api\HL\Search\CursorPagination;
use Glpi\Api\HL\Selection\DefaultProvider;
use Glpi\Api\HL\Selection\SelectionContext;
use Glpi\Api\HL\Selection\SelectionProvider;
use Glpi\Api\HL\Selection\SelectionResolver;
use Glpi\Http\JSONResponse;
use Glpi\Http\Request;
use Glpi\Http\Response;
use LogicException;

final class SelectableValuesController extends AbstractController
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    protected static function getRawKnownSchemas(): array
    {
        return [
            'SelectableValue' => [
                'x-version-introduced' => '2.4.0',
                'type' => Doc\Schema::TYPE_OBJECT,
                'description' => 'A value that can be selected for a property',
                'properties' => [
                    'type' => ['type' => Doc\Schema::TYPE_STRING],
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'label' => ['type' => Doc\Schema::TYPE_STRING],
                    'code' => ['type' => Doc\Schema::TYPE_STRING, 'description' => 'Only present for locations, in the standard interface'],
                    'alias' => ['type' => Doc\Schema::TYPE_STRING, 'description' => 'Only present for locations'],
                    'product_number' => ['type' => Doc\Schema::TYPE_STRING, 'description' => 'Only present for models'],
                    'entity' => [
                        'type' => Doc\Schema::TYPE_OBJECT,
                        'description' => 'The entity of the value, only present if the values of this type belong to an entity',
                        'x-full-schema' => 'Entity',
                        'properties' => [
                            'id' => [
                                'type' => Doc\Schema::TYPE_INTEGER,
                                'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                                'readOnly' => true,
                            ],
                            'name' => ['type' => Doc\Schema::TYPE_STRING],
                            'completename' => ['type' => Doc\Schema::TYPE_STRING],
                        ],
                    ],
                ],
            ],
        ];
    }

    #[Route(path: '/SelectableValues/{schema_name}/{property}', methods: ['GET'], requirements: [
        'schema_name' => '\w+',
        'property' => '\w+',
    ], tags: ['Selectable values'])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        description: 'List the values that can be selected for a property with the `x-selectable` extension. Requires the right to create the item, or to update it if an ID is given. If there are more values, the next page can be requested with the `GLPI-Next-Cursor` response header.',
        parameters: [
            new Doc\Parameter(
                name: 'id',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                description: 'The ID of the item being updated. Omit it when creating an item.',
            ),
            new Doc\Parameter(
                name: 'entity',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                description: 'The entity of the item being created. Defaults to the active entity. Ignored when an ID is given.',
            ),
            new Doc\Parameter(
                name: 'search',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                description: 'The text to search in the labels and in the properties of the target schema with the `x-reference` extension',
            ),
            new Doc\Parameter(
                // PHP only parses repeated query parameters as an array with the brackets
                name: 'exclude[]',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_ARRAY,
                    items: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64)
                ),
                description: 'The IDs of the values to exclude',
            ),
            new Doc\Parameter(
                name: 'limit',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, default: self::DEFAULT_LIMIT),
                description: 'The maximum number of values to return, up to 100',
            ),
            new Doc\Parameter(
                name: 'cursor',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                description: 'The cursor returned with the previous page. The other parameters must not change between pages.',
            ),
        ],
        responses: [
            new Doc\Response(schema: new Doc\SchemaReference('SelectableValue[]')),
        ]
    )]
    public function listSelectableValues(Request $request): Response
    {
        $schema = $this->getReadableSchema($request, $request->getAttribute('schema_name'));
        $property = $schema['properties'][$request->getAttribute('property')] ?? null;
        if ($property === null) {
            return self::getNotFoundErrorResponse();
        }

        $item = getItemForItemtype($schema['x-itemtype'] ?? '');
        if (!$item instanceof CommonDBTM || !($property['x-selectable'] ?? false)) {
            return new JSONResponse(
                self::getErrorResponseBody(self::ERROR_ITEM_NOT_FOUND, 'Not found', 'This property is not selectable'),
                404
            );
        }

        try {
            $items_id = self::getIntegerParameter($request, 'id', 1);
            if ($items_id !== null && !$item->getFromDB($items_id)) {
                return self::getNotFoundErrorResponse();
            }

            $context = self::createContext(
                $request,
                $item,
                $property['x-itemtype'],
                self::getReferenceFields($this->getReadableSchema($request, $property['x-full-schema'] ?? ''))
            );
            $provider = self::getProvider($property['x-selectable']);
            if (!$provider->isAllowed($context)) {
                return self::getAccessDeniedErrorResponse();
            }

            $page = SelectionResolver::resolve($provider->getSource($context), $context);
        } catch (APIException $e) {
            return new JSONResponse(
                self::getErrorResponseBody(self::ERROR_INVALID_PARAMETER, $e->getUserMessage(), $e->getDetails()),
                400
            );
        }

        return $page->next_cursor === null
            ? new JSONResponse($page->values)
            : new JSONResponse($page->values, 206, ['GLPI-Next-Cursor' => $page->next_cursor]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getReadableSchema(Request $request, string $schema_name): array
    {
        $api_version = Router::normalizeAPIVersion($this->getAPIVersion($request));
        $schema = Schemas::getInstance($api_version)->getSchema($schema_name);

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
     * @param class-string<CommonDBTM> $target_itemtype
     * @param array<string, string> $reference_fields
     * @throws APIException
     */
    private static function createContext(Request $request, CommonDBTM $item, string $target_itemtype, array $reference_fields): SelectionContext
    {
        $entity = self::getIntegerParameter($request, 'entity', 0) ?? (int) $_SESSION['glpiactive_entity'];

        return new SelectionContext(
            item: $item,
            target_itemtype: $target_itemtype,
            entities_id: $item->isNewItem() ? $entity : max(0, $item->getEntityID()),
            reference_fields: $reference_fields,
            search: self::getStringParameter($request, 'search') ?? '',
            excluded_ids: self::getExcludedIds($request),
            limit: min(self::getIntegerParameter($request, 'limit', 1) ?? self::DEFAULT_LIMIT, self::MAX_LIMIT),
            cursor: self::getCursor($request),
        );
    }

    /**
     * @throws APIException
     */
    private static function getCursor(Request $request): ?string
    {
        $cursor = self::getStringParameter($request, 'cursor');
        if ($cursor !== null && CursorPagination::decodeCursorToken($cursor)['type'] !== CursorPagination::TYPE_NEXT) {
            throw self::getInvalidParameterException('cursor');
        }

        return $cursor;
    }

    /**
     * @return list<int>
     * @throws APIException
     */
    private static function getExcludedIds(Request $request): array
    {
        $ids = $request->getParameter('exclude') ?? [];
        if (!is_array($ids)) {
            throw self::getInvalidParameterException('exclude');
        }

        return array_map(
            static fn(mixed $id): int => self::toInteger($id, 1) ?? throw self::getInvalidParameterException('exclude'),
            array_values($ids)
        );
    }

    /**
     * @throws APIException
     */
    private static function getStringParameter(Request $request, string $name): ?string
    {
        $value = $request->getParameter($name);
        if ($value !== null && !is_string($value)) {
            throw self::getInvalidParameterException($name);
        }

        return $value === '' ? null : $value;
    }

    /**
     * @throws APIException
     */
    private static function getIntegerParameter(Request $request, string $name, int $minimum): ?int
    {
        $value = $request->getParameter($name);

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
}
