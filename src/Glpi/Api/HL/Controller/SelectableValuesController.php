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

use Entity;
use Glpi\Api\HL\APIException;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\RouteVersion;
use Glpi\Api\HL\Selection\SelectableValuesFinder;
use Glpi\Http\JSONResponse;
use Glpi\Http\Request;
use Glpi\Http\Response;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use stdClass;

final class SelectableValuesController extends AbstractController
{
    protected static function getRawKnownSchemas(): array
    {
        $value_schema = [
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
                    'x-itemtype' => Entity::class,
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
        ];

        return [
            'SelectableValue' => $value_schema,
            'SelectableValues' => [
                'x-version-introduced' => '2.4.0',
                'x-singleton' => true,
                'x-graphql-resolver' => [self::class, 'graphQLResolveSelectableValues'],
                'x-graphql-query-args' => [
                    'schema_name' => ['type' => Type::string()],
                    'property' => ['type' => Type::string()],
                    'id' => ['type' => Type::int()],
                    'entity' => ['type' => Type::int()],
                    'search' => ['type' => Type::string()],
                    'exclude' => ['type' => Type::listOf(Type::int())],
                    'limit' => ['type' => Type::int()],
                    'cursor' => ['type' => Type::string()],
                ],
                'type' => Doc\Schema::TYPE_OBJECT,
                'description' => 'A page of values that can be selected for a property. Only used by the GraphQL API.',
                'properties' => [
                    'values' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'x-full-schema' => 'SelectableValue',
                            'properties' => $value_schema['properties'],
                        ],
                    ],
                    'next_cursor' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'description' => 'The cursor of the next page, or null if this is the last one',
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
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, default: SelectableValuesFinder::DEFAULT_LIMIT),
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
        try {
            $page = SelectableValuesFinder::find(
                $request->getAttribute('schema_name'),
                $request->getAttribute('property'),
                $request->getParameters(),
                $this->getAPIVersion($request)
            );
        } catch (APIException $e) {
            return self::getErrorResponse($e);
        }

        return $page->next_cursor === null
            ? new JSONResponse($page->values)
            : new JSONResponse($page->values, 206, ['GLPI-Next-Cursor' => $page->next_cursor]);
    }

    /**
     * @param array<string, mixed>|null $source
     * @param array<string, mixed> $args
     * @return mixed The page for the query itself, or the value of one of the fields of the page
     * @throws UserError
     */
    public static function graphQLResolveSelectableValues(?array $source, array $args, stdClass $context, ResolveInfo $info): mixed
    {
        // GraphQL also uses this resolver for the fields of the page
        if ($source !== null) {
            return $source[$info->fieldName];
        }

        try {
            $page = SelectableValuesFinder::find(
                $args['schema_name'] ?? '',
                $args['property'] ?? '',
                $args,
                $context->api_version
            );
        } catch (APIException $e) {
            throw new UserError(is_string($e->getDetails()) ? $e->getDetails() : $e->getUserMessage(), $e->getCode(), $e);
        }

        return [
            'values' => array_map(self::formatValueForGraphQL(...), $page->values),
            'next_cursor' => $page->next_cursor,
        ];
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private static function formatValueForGraphQL(array $value): array
    {
        // The default resolver loads linked items from the ID found under this key
        return isset($value['entity']) ? $value + ['entity' . chr(0x1F) . 'id' => $value['entity']['id']] : $value;
    }

    private static function getErrorResponse(APIException $e): Response
    {
        return match ($e->getCode()) {
            403 => self::getAccessDeniedErrorResponse(),
            404 => new JSONResponse(
                self::getErrorResponseBody(self::ERROR_ITEM_NOT_FOUND, $e->getUserMessage(), $e->getDetails()),
                404
            ),
            default => new JSONResponse(
                self::getErrorResponseBody(self::ERROR_INVALID_PARAMETER, $e->getUserMessage(), $e->getDetails()),
                400
            ),
        };
    }
}
