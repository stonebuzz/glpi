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

namespace tests\units\Glpi\Api\HL\Controller;

use AutoUpdateSystem;
use Computer;
use ComputerModel;
use ComputerType;
use DropdownTranslation;
use DropdownVisibility;
use Entity;
use Glpi\Api\HL\GraphQL\SchemaGenerator;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Http\Request;
use Glpi\Tests\HLAPICallAsserter;
use Glpi\Tests\HLAPITestCase;
use Location;
use Manufacturer;
use Monitor;
use Network;
use PHPUnit\Framework\Attributes\DataProvider;
use State;

use function Safe\json_decode;

class SelectableValuesControllerTest extends HLAPITestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{status: int, values: array<mixed>, headers: array<string, mixed>}
     */
    private function fetch(string $path, array $parameters = []): array
    {
        $request = new Request('GET', '/SelectableValues/' . $path);
        foreach ($parameters as $name => $value) {
            $request->setParameter($name, $value);
        }

        $result = ['status' => 0, 'values' => [], 'headers' => []];
        $this->api->call($request, static function (HLAPICallAsserter $call) use (&$result): void {
            $call->response
                ->status(static function (int $status) use (&$result): void {
                    $result['status'] = $status;
                })
                ->headers(static function (array $headers) use (&$result): void {
                    $result['headers'] = $headers;
                })
                ->jsonContent(static function (array $content) use (&$result): void {
                    $result['values'] = $content;
                });
        }, false);

        return $result;
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<string>
     */
    private function fetchLabels(string $path, array $parameters = []): array
    {
        $result = $this->fetch($path, $parameters);
        $this->assertContains($result['status'], [200, 206]);

        return array_column($result['values'], 'label');
    }

    /**
     * @return iterable<string, array{property: string, itemtype: class-string, reference_values?: array<string, mixed>}>
     */
    public static function simplePropertyProvider(): iterable
    {
        yield 'manufacturer' => ['property' => 'manufacturer', 'itemtype' => Manufacturer::class];
        yield 'model' => ['property' => 'model', 'itemtype' => ComputerModel::class, 'reference_values' => ['product_number' => null]];
        yield 'type' => ['property' => 'type', 'itemtype' => ComputerType::class];
        yield 'network' => ['property' => 'network', 'itemtype' => Network::class];
        yield 'autoupdatesystem' => ['property' => 'autoupdatesystem', 'itemtype' => AutoUpdateSystem::class];
    }

    /**
     * @param array<string, mixed> $reference_values
     */
    #[DataProvider('simplePropertyProvider')]
    public function testSimpleProperty(string $property, string $itemtype, array $reference_values = []): void
    {
        $item = $this->createItem($itemtype, ['name' => 'Selectable value']);

        $result = $this->fetch("Computer/$property", ['search' => 'Selectable val']);

        $this->assertSame(200, $result['status']);
        $this->assertSame(
            [['type' => $itemtype, 'id' => $item->getID(), 'label' => 'Selectable value', ...$reference_values]],
            $result['values']
        );
    }

    public function testTreePropertyUsesCompleteName(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $parent = $this->createItem(Location::class, ['name' => 'Selectable France', 'entities_id' => $entity_id]);
        $this->createItem(Location::class, [
            'name' => 'Paris',
            'entities_id' => $entity_id,
            'locations_id' => $parent->getID(),
        ]);

        $this->assertSame(
            ['Selectable France', 'Selectable France > Paris'],
            $this->fetchLabels('Computer/location', ['search' => 'Selectable France', 'entity' => $entity_id])
        );
    }

    public function testValuesAreAvailableWithoutRightOnTarget(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $this->createItem(Location::class, ['name' => 'Selectable location', 'entities_id' => $entity_id]);
        $_SESSION['glpiactiveprofile'][Location::$rightname] = 0;

        $this->assertSame(
            ['Selectable location'],
            $this->fetchLabels('Computer/location', ['search' => 'Selectable', 'entity' => $entity_id])
        );
    }

    public function testCreationRequiresCreateRight(): void
    {
        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ | UPDATE;

        $this->assertSame(403, $this->fetch('Computer/manufacturer')['status']);
    }

    public function testUpdateRequiresUpdateRight(): void
    {
        $computer = $this->createItem(Computer::class, [
            'name' => 'Computer',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ | CREATE;
        $this->assertSame(403, $this->fetch('Computer/manufacturer', ['id' => $computer->getID()])['status']);

        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ | UPDATE;
        $this->assertSame(200, $this->fetch('Computer/manufacturer', ['id' => $computer->getID(), 'search' => 'none'])['status']);
    }

    public function testValuesAreRestrictedToEntity(): void
    {
        $root_id = $this->getTestRootEntity(true);
        $child_1_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $child_2_id = getItemByTypeName(Entity::class, '_test_child_2', true);
        $this->createItems(Location::class, [
            ['name' => 'Selectable root recursive', 'entities_id' => $root_id, 'is_recursive' => 1],
            ['name' => 'Selectable root only', 'entities_id' => $root_id, 'is_recursive' => 0],
            ['name' => 'Selectable child 1', 'entities_id' => $child_1_id],
            ['name' => 'Selectable child 2', 'entities_id' => $child_2_id],
        ]);
        $computer = $this->createItem(Computer::class, ['name' => 'Computer', 'entities_id' => $child_1_id]);
        $expected = ['Selectable child 1', 'Selectable root recursive'];

        $this->assertSame(
            $expected,
            $this->fetchLabels('Computer/location', ['search' => 'Selectable', 'entity' => $child_1_id])
        );
        $this->assertSame(
            $expected,
            $this->fetchLabels('Computer/location', ['search' => 'Selectable', 'id' => $computer->getID()])
        );
        $this->assertSame(
            $expected,
            $this->fetchLabels('Computer/location', [
                'search' => 'Selectable',
                'id' => $computer->getID(),
                'entity' => $child_2_id,
            ])
        );
    }

    public function testValuesContainTheirEntity(): void
    {
        $root = getItemByTypeName(Entity::class, '_test_root_entity');
        $child = getItemByTypeName(Entity::class, '_test_child_1');
        $this->createItems(Location::class, [
            ['name' => 'Selectable child', 'entities_id' => $child->getID()],
            ['name' => 'Selectable root', 'entities_id' => $root->getID(), 'is_recursive' => 1],
        ]);

        $result = $this->fetch('Computer/location', ['search' => 'Selectable', 'entity' => $child->getID()]);

        $this->assertSame(
            array_map(
                static fn(Entity $entity): array => [
                    'id' => $entity->getID(),
                    'name' => $entity->fields['name'],
                    'completename' => $entity->fields['completename'],
                ],
                [$child, $root]
            ),
            array_column($result['values'], 'entity')
        );
    }

    /**
     * @return iterable<string, array{search: string}>
     */
    public static function locationReferenceSearchProvider(): iterable
    {
        yield 'code' => ['search' => 'REF-01'];
        yield 'alias' => ['search' => 'Headquarters'];
    }

    #[DataProvider('locationReferenceSearchProvider')]
    public function testLocationReferenceFieldsAreReturnedAndSearched(string $search): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $this->createItems(Location::class, [
            ['name' => 'Selectable A', 'entities_id' => $entity_id, 'code' => 'REF-01', 'alias' => 'Headquarters'],
            ['name' => 'Selectable B', 'entities_id' => $entity_id],
        ]);

        $result = $this->fetch('Computer/location', ['search' => $search, 'entity' => $entity_id]);

        $this->assertSame(['Selectable A'], array_column($result['values'], 'label'));
        $this->assertSame('REF-01', $result['values'][0]['code']);
        $this->assertSame('Headquarters', $result['values'][0]['alias']);
    }

    public function testLocationCodeIsHiddenFromHelpdesk(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $this->createItem(Location::class, [
            'name' => 'Selectable A',
            'entities_id' => $entity_id,
            'code' => 'REF-01',
            'alias' => 'Headquarters',
        ]);
        $_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';

        $this->assertSame([], $this->fetchLabels('Computer/location', ['search' => 'REF-01', 'entity' => $entity_id]));

        $result = $this->fetch('Computer/location', ['search' => 'Headquarters', 'entity' => $entity_id]);
        $this->assertCount(1, $result['values']);
        $this->assertArrayNotHasKey('code', $result['values'][0]);
    }

    public function testModelProductNumberIsReturnedAndSearched(): void
    {
        $this->createItem(ComputerModel::class, ['name' => 'Selectable model', 'product_number' => 'PN-0042']);

        $result = $this->fetch('Computer/model', ['search' => 'PN-0042']);

        $this->assertSame(['Selectable model'], array_column($result['values'], 'label'));
        $this->assertSame('PN-0042', $result['values'][0]['product_number']);
    }

    public function testInaccessibleEntityIsRefused(): void
    {
        $child_1_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $child_2_id = getItemByTypeName(Entity::class, '_test_child_2', true);
        $this->createItem(Location::class, ['name' => 'Selectable child 2', 'entities_id' => $child_2_id]);
        $this->setEntity($child_1_id, false);

        $this->assertSame(403, $this->fetch('Computer/location', ['entity' => $child_2_id])['status']);
        $this->assertSame([], $this->fetchLabels('Computer/location', ['search' => 'Selectable']));
    }

    public function testPaginationReturnsEachValueOnce(): void
    {
        global $DB;

        $names = ['Selectable A', 'Selectable B', 'Selectable B', 'Selectable B', 'Selectable C', null, null];
        $ids = [];
        foreach ($names as $name) {
            $DB->insert(Manufacturer::getTable(), ['name' => $name]);
            $ids[] = $DB->insertId();
        }

        $found_ids = [];
        $parameters = ['limit' => 2];
        do {
            $result = $this->fetch('Computer/manufacturer', $parameters);
            $next_cursor = ((array) ($result['headers']['GLPI-Next-Cursor'] ?? []))[0] ?? null;
            $this->assertSame($next_cursor === null ? 200 : 206, $result['status']);
            $this->assertLessThanOrEqual(2, count($result['values']));
            $found_ids = [...$found_ids, ...array_column($result['values'], 'id')];
            $parameters['cursor'] = $next_cursor;
        } while ($next_cursor !== null);

        $this->assertSame(array_unique($found_ids), $found_ids);
        $this->assertCount(countElementsInTable(Manufacturer::getTable()), $found_ids);
        $this->assertSame([], array_diff($ids, $found_ids));
    }

    public function testPaginationWithLegacyEncodedLabels(): void
    {
        global $DB;

        foreach (['Selectable R&#38;D', 'Selectable R&A', 'Selectable R&Z'] as $name) {
            $DB->insert(Manufacturer::getTable(), ['name' => $name]);
        }
        $DB->setMustUnsanitizeData(true);

        $labels = [];
        $cursor = null;
        for ($page = 0; $page < 3; $page++) {
            $result = $this->fetch('Computer/manufacturer', ['search' => 'Selectable', 'limit' => 1, 'cursor' => $cursor]);
            $labels = [...$labels, ...array_column($result['values'], 'label')];
            $cursor = ((array) ($result['headers']['GLPI-Next-Cursor'] ?? []))[0] ?? null;
        }

        $this->assertSame(['Selectable R&D', 'Selectable R&A', 'Selectable R&Z'], $labels);
        $this->assertNull($cursor);
    }

    public function testLegacyEncodedCompleteNamesAreDecoded(): void
    {
        global $DB;

        $entity_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $location = $this->createItem(Location::class, ['name' => 'Selectable room', 'entities_id' => $entity_id]);
        $DB->update(Location::getTable(), ['completename' => 'Selectable R&#38;D > Room'], ['id' => $location->getID()]);
        $DB->update(Entity::getTable(), ['completename' => 'Root > R&#38;D'], ['id' => $entity_id]);
        $DB->setMustUnsanitizeData(true);

        $value = $this->fetch('Computer/location', ['search' => 'Selectable', 'entity' => $entity_id])['values'][0];

        $this->assertSame('Selectable R&D > Room', $value['label']);
        $this->assertSame('Root > R&D', $value['entity']['completename']);
    }

    public function testExcludedValuesAreNotReturned(): void
    {
        $excluded = $this->createItem(Manufacturer::class, ['name' => 'Selectable excluded']);
        $this->createItem(Manufacturer::class, ['name' => 'Selectable kept']);

        $this->assertSame(
            ['Selectable kept'],
            $this->fetchLabels('Computer/manufacturer', ['search' => 'Selectable', 'exclude' => [$excluded->getID()]])
        );
    }

    public function testStatusIsRestrictedToVisibleStates(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        [$computer_state, $monitor_state] = $this->createItems(State::class, [
            ['name' => 'Selectable computer state', 'entities_id' => $entity_id],
            ['name' => 'Selectable monitor state', 'entities_id' => $entity_id],
        ]);
        $this->setVisibleItemtype($computer_state, Computer::class);
        $this->setVisibleItemtype($monitor_state, Monitor::class);

        $this->assertSame(
            ['Selectable computer state'],
            $this->fetchLabels('Computer/status', ['search' => 'Selectable', 'entity' => $entity_id])
        );
    }

    private function setVisibleItemtype(State $state, string $visible_itemtype): void
    {
        global $DB;

        $DB->delete(DropdownVisibility::getTable(), ['itemtype' => State::class, 'items_id' => $state->getID()]);
        $DB->insert(DropdownVisibility::getTable(), [
            'itemtype' => State::class,
            'items_id' => $state->getID(),
            'visible_itemtype' => $visible_itemtype,
            'is_visible' => 1,
        ]);
    }

    public function testTranslatedLabels(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['translate_dropdowns'] = 1;
        [$first, $second] = $this->createItems(ComputerType::class, [
            ['name' => 'Selectable A'],
            ['name' => 'Selectable B'],
        ]);
        $this->createItems(DropdownTranslation::class, [
            ['itemtype' => ComputerType::class, 'items_id' => $first->getID(), 'language' => 'fr_FR', 'field' => 'name', 'value' => 'Traduit Z'],
            ['itemtype' => ComputerType::class, 'items_id' => $second->getID(), 'language' => 'fr_FR', 'field' => 'name', 'value' => 'Traduit Y'],
        ]);
        $_SESSION['glpilanguage'] = 'fr_FR';
        $_SESSION['glpi_dropdowntranslations'] = DropdownTranslation::getAvailableTranslations('fr_FR');

        $this->assertSame(['Traduit Z', 'Traduit Y'], $this->fetchLabels('Computer/type', ['search' => 'Traduit']));
        $this->assertSame(['Traduit Z', 'Traduit Y'], $this->fetchLabels('Computer/type', ['search' => 'Selectable']));
    }

    public function testEmptyTranslationFallsBackToOriginalLabel(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['translate_dropdowns'] = 1;
        $type = $this->createItem(ComputerType::class, ['name' => 'Selectable type']);
        $this->createItem(DropdownTranslation::class, [
            'itemtype' => ComputerType::class,
            'items_id' => $type->getID(),
            'language' => 'fr_FR',
            'field' => 'name',
            'value' => '',
        ]);
        $_SESSION['glpilanguage'] = 'fr_FR';
        $_SESSION['glpi_dropdowntranslations'] = DropdownTranslation::getAvailableTranslations('fr_FR');

        $this->assertSame(['Selectable type'], $this->fetchLabels('Computer/type', ['search' => 'Selectable type']));
    }

    /**
     * @return iterable<string, array{path: string, parameters: array<string, mixed>, status: int}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'unknown schema' => ['path' => 'NotASchema/location', 'parameters' => [], 'status' => 404];
        yield 'unknown property' => ['path' => 'Computer/not_a_property', 'parameters' => [], 'status' => 404];
        yield 'not selectable property' => ['path' => 'Computer/user', 'parameters' => [], 'status' => 404];
        yield 'schema without selectable property' => ['path' => 'Monitor/location', 'parameters' => [], 'status' => 404];
        yield 'unknown item' => ['path' => 'Computer/location', 'parameters' => ['id' => 999999999], 'status' => 404];
        yield 'invalid id' => ['path' => 'Computer/location', 'parameters' => ['id' => 'abc'], 'status' => 400];
        yield 'invalid entity' => ['path' => 'Computer/location', 'parameters' => ['entity' => '-1'], 'status' => 400];
        yield 'invalid limit' => ['path' => 'Computer/location', 'parameters' => ['limit' => '0'], 'status' => 400];
        yield 'invalid search' => ['path' => 'Computer/location', 'parameters' => ['search' => ['a']], 'status' => 400];
        yield 'invalid exclusion' => ['path' => 'Computer/location', 'parameters' => ['exclude' => ['a']], 'status' => 400];
        yield 'invalid cursor' => ['path' => 'Computer/location', 'parameters' => ['cursor' => 'invalid'], 'status' => 400];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('invalidRequestProvider')]
    public function testInvalidRequest(string $path, array $parameters, int $status): void
    {
        $this->assertSame($status, $this->fetch($path, $parameters)['status']);
    }

    /**
     * @return iterable<string, array{path: string, detail: string|null}>
     */
    public static function notFoundDetailProvider(): iterable
    {
        yield 'property not selectable' => ['path' => 'Computer/user', 'detail' => 'This property is not selectable'];
        yield 'itemtype not supported yet' => ['path' => 'Monitor/location', 'detail' => 'This property is not selectable'];
        yield 'unknown property' => ['path' => 'Computer/not_a_property', 'detail' => null];
        yield 'unknown schema' => ['path' => 'NotASchema/location', 'detail' => null];
    }

    #[DataProvider('notFoundDetailProvider')]
    public function testNotFoundDetail(string $path, ?string $detail): void
    {
        $result = $this->fetch($path);

        $this->assertSame(404, $result['status']);
        $this->assertSame('ERROR_ITEM_NOT_FOUND', $result['values']['status']);
        $this->assertSame($detail, $result['values']['detail']);
    }

    public function testCursorFromAnotherSortOrderIsRefused(): void
    {
        $this->createItems(Manufacturer::class, [['name' => 'Selectable A'], ['name' => 'Selectable B']]);
        $first_page = $this->fetch('Computer/manufacturer', ['search' => 'Selectable', 'limit' => 1]);
        $cursor = ((array) $first_page['headers']['GLPI-Next-Cursor'])[0];

        $this->assertSame(400, $this->fetch('Computer/location', ['cursor' => $cursor])['status']);
    }

    public function testRouteIsNotAvailableBeforeVersion24(): void
    {
        $this->assertFalse($this->api->hasMatch(
            (new Request('GET', '/SelectableValues/Computer/location'))->withHeader('GLPI-API-Version', '2.3.0')
        ));
        $this->assertTrue($this->api->hasMatch(new Request('GET', '/SelectableValues/Computer/location')));
    }

    /**
     * @return array{data?: array<string, mixed>, errors?: list<array<string, mixed>>}
     */
    private function queryGraphQL(string $query): array
    {
        $response = $this->graphql->getRouter()->handleRequest(new Request('POST', '/GraphQL', [], $query));

        return json_decode((string) $response->getBody(), true);
    }

    public function testGraphQLReturnsValuesWithReferenceFields(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $location = $this->createItem(Location::class, [
            'name' => 'Selectable A',
            'entities_id' => $entity_id,
            'code' => 'REF-01',
            'alias' => 'Headquarters',
        ]);

        $result = $this->queryGraphQL(<<<GRAPHQL
            query {
                SelectableValues(schema_name: "Computer", property: "location", search: "REF-01", entity: $entity_id) {
                    values { type id label code alias product_number }
                    next_cursor
                }
            }
        GRAPHQL);

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame(
            [
                'values' => [[
                    'type' => Location::class,
                    'id' => $location->getID(),
                    'label' => 'Selectable A',
                    'code' => 'REF-01',
                    'alias' => 'Headquarters',
                    'product_number' => null,
                ]],
                'next_cursor' => null,
            ],
            $result['data']['SelectableValues']
        );
    }

    public function testGraphQLLocationCodeIsHiddenFromHelpdesk(): void
    {
        $entity_id = $this->getTestRootEntity(true);
        $this->createItem(Location::class, [
            'name' => 'Selectable A',
            'entities_id' => $entity_id,
            'code' => 'REF-01',
            'alias' => 'Headquarters',
        ]);
        $_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';

        $result = $this->queryGraphQL(<<<GRAPHQL
            query {
                by_code: SelectableValues(schema_name: "Computer", property: "location", search: "REF-01", entity: $entity_id) {
                    values { label }
                }
                by_alias: SelectableValues(schema_name: "Computer", property: "location", search: "Headquarters", entity: $entity_id) {
                    values { label code }
                }
            }
        GRAPHQL);

        $this->assertSame([], $result['data']['by_code']['values']);
        $this->assertSame([['label' => 'Selectable A', 'code' => null]], $result['data']['by_alias']['values']);
    }

    public function testGraphQLPaginationAndExclusion(): void
    {
        $manufacturers = $this->createItems(Manufacturer::class, [
            ['name' => 'Selectable A'],
            ['name' => 'Selectable B'],
            ['name' => 'Selectable C'],
            ['name' => 'Selectable D'],
        ]);
        $arguments = sprintf(
            'schema_name: "Computer", property: "manufacturer", search: "Selectable", limit: 2, exclude: [%d]',
            $manufacturers[1]->getID()
        );

        $first_page = $this->queryGraphQL("query { SelectableValues($arguments) { values { label } next_cursor } }");
        $first_page = $first_page['data']['SelectableValues'];
        $this->assertSame(['Selectable A', 'Selectable C'], array_column($first_page['values'], 'label'));
        $this->assertNotNull($first_page['next_cursor']);

        $second_page = $this->queryGraphQL(
            "query { SelectableValues($arguments, cursor: \"{$first_page['next_cursor']}\") { values { label } next_cursor } }"
        );
        $this->assertSame(
            ['values' => [['label' => 'Selectable D']], 'next_cursor' => null],
            $second_page['data']['SelectableValues']
        );
    }

    public function testGraphQLCanBeCombinedWithOtherQueries(): void
    {
        $this->createItem(Manufacturer::class, ['name' => 'Selectable A']);

        $result = $this->queryGraphQL(<<<GRAPHQL
            query {
                SelectableValues(schema_name: "Computer", property: "manufacturer", search: "Selectable") { values { label } }
                Computer(id: 1) { id name }
            }
        GRAPHQL);

        $this->assertSame([['label' => 'Selectable A']], $result['data']['SelectableValues']['values']);
        $this->assertSame([['id' => 1, 'name' => '_test_pc01']], $result['data']['Computer']);
    }

    /**
     * @return iterable<string, array{entity_right: int, comment: string|null}>
     */
    public static function graphQLEntityRightProvider(): iterable
    {
        yield 'with right' => ['entity_right' => READ, 'comment' => 'Restricted comment'];
        yield 'without right' => ['entity_right' => 0, 'comment' => null];
    }

    #[DataProvider('graphQLEntityRightProvider')]
    public function testGraphQLEntityFieldsDependOnRight(int $entity_right, ?string $comment): void
    {
        global $DB;

        $root = getItemByTypeName(Entity::class, '_test_root_entity');
        $DB->update(Entity::getTable(), ['comment' => 'Restricted comment'], ['id' => $root->getID()]);
        $this->createItem(Location::class, ['name' => 'Selectable root', 'entities_id' => $root->getID()]);
        $_SESSION['glpiactiveprofile'][Entity::$rightname] = $entity_right;

        $result = $this->queryGraphQL(<<<GRAPHQL
            query {
                SelectableValues(schema_name: "Computer", property: "location", search: "Selectable", entity: {$root->getID()}) {
                    values { entity { id name completename comment } }
                }
            }
        GRAPHQL);

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame(
            [[
                'entity' => [
                    'id' => $root->getID(),
                    'name' => $root->fields['name'],
                    'completename' => $root->fields['completename'],
                    'comment' => $comment,
                ],
            ]],
            $result['data']['SelectableValues']['values']
        );
    }

    public function testGraphQLInaccessibleParentEntityIsNullAsInOtherQueries(): void
    {
        $root_id = $this->getTestRootEntity(true);
        $child_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $location = $this->createItem(Location::class, ['name' => 'Selectable root', 'entities_id' => $root_id, 'is_recursive' => 1]);
        $computer = $this->createItem(Computer::class, [
            'name' => 'Computer',
            'entities_id' => $child_id,
            'locations_id' => $location->getID(),
        ]);
        $this->setEntity($child_id, false);

        $result = $this->queryGraphQL(<<<GRAPHQL
            query {
                SelectableValues(schema_name: "Computer", property: "location", search: "Selectable") {
                    values { label entity { id name } }
                }
                Computer(id: {$computer->getID()}) { location { name entity { id name } } }
            }
        GRAPHQL);

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame([['label' => 'Selectable root', 'entity' => null]], $result['data']['SelectableValues']['values']);
        $this->assertSame([['location' => ['name' => 'Selectable root', 'entity' => null]]], $result['data']['Computer']);
    }

    public function testGraphQLRequiresCreateRight(): void
    {
        $_SESSION['glpiactiveprofile'][Computer::$rightname] = READ | UPDATE;

        $result = $this->queryGraphQL(
            'query { SelectableValues(schema_name: "Computer", property: "manufacturer") { values { id } } }'
        );

        $this->assertNull($result['data']['SelectableValues']);
        $this->assertSame("You don't have permission to perform this action.", $result['errors'][0]['message']);
    }

    /**
     * @return iterable<string, array{arguments: string, message: string}>
     */
    public static function invalidGraphQLQueryProvider(): iterable
    {
        yield 'missing schema' => ['arguments' => 'property: "location"', 'message' => 'Not found'];
        yield 'unknown schema' => ['arguments' => 'schema_name: "NotASchema", property: "location"', 'message' => 'Not found'];
        yield 'unknown property' => ['arguments' => 'schema_name: "Computer", property: "not_a_property"', 'message' => 'Not found'];
        yield 'not selectable' => ['arguments' => 'schema_name: "Computer", property: "user"', 'message' => 'This property is not selectable'];
        yield 'invalid limit' => ['arguments' => 'schema_name: "Computer", property: "location", limit: 0', 'message' => 'Invalid value for the `limit` parameter'];
        yield 'invalid exclusion' => ['arguments' => 'schema_name: "Computer", property: "location", exclude: [0]', 'message' => 'Invalid value for the `exclude` parameter'];
    }

    #[DataProvider('invalidGraphQLQueryProvider')]
    public function testInvalidGraphQLQuery(string $arguments, string $message): void
    {
        $result = $this->queryGraphQL("query { SelectableValues($arguments) { values { id } } }");

        $this->assertNull($result['data']['SelectableValues']);
        $this->assertSame($message, $result['errors'][0]['message']);
    }

    public function testGraphQLQueryIsNotAvailableBeforeVersion24(): void
    {
        $fields = static fn(string $version): array => array_keys(
            (new SchemaGenerator($version))->getSchema()->getQueryType()->getFields()
        );

        $this->assertNotContains('SelectableValues', $fields('2.3.0'));
        $this->assertContains('SelectableValues', $fields('2.4.0'));
    }
}
