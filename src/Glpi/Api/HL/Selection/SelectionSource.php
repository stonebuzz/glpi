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
final readonly class SelectionSource
{
    /**
     * @param class-string<CommonDBTM> $itemtype
     * @param string $label_field Field of the itemtype table used as label, search field and sort
     * @param bool $has_entity Whether the values belong to an entity
     * @param array<string, mixed> $left_joins
     * @param list<array<int|string, mixed>> $criteria
     */
    public function __construct(
        public string $itemtype,
        public string $label_field,
        public bool $has_entity,
        public array $left_joins = [],
        public array $criteria = [],
    ) {}

    /**
     * @param array<string, mixed> $left_joins
     * @param array<int|string, mixed> $criteria
     */
    public function withRestriction(array $left_joins, array $criteria): self
    {
        return new self(
            $this->itemtype,
            $this->label_field,
            $this->has_entity,
            [...$this->left_joins, ...$left_joins],
            [...$this->criteria, $criteria]
        );
    }
}
