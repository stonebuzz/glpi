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

use CommonDBTM;

/**
 * @internal
 */
final readonly class SelectionContext
{
    /**
     * @param CommonDBTM $item Item being updated, or an empty item on creation
     * @param class-string<CommonDBTM> $target_itemtype
     * @param int $entities_id Entity of the item being created or updated
     * @param array<string, string> $reference_fields Additional fields to return and search: property name => SQL field of the target table
     * @param list<int> $excluded_ids
     */
    public function __construct(
        public CommonDBTM $item,
        public string $target_itemtype,
        public int $entities_id,
        public array $reference_fields,
        public string $search,
        public array $excluded_ids,
        public int $limit,
        public ?string $cursor,
    ) {}
}
