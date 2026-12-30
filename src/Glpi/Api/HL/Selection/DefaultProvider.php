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
use CommonTreeDropdown;
use Dropdown;
use LogicException;

/**
 * @internal
 */
class DefaultProvider implements SelectionProvider
{
    public function isAllowed(SelectionContext $context): bool
    {
        $item = $context->item;
        if (!$item->isNewItem()) {
            return $item->can($item->getID(), UPDATE);
        }

        $input = $item->isEntityAssign() ? ['entities_id' => $context->entities_id] : [];

        return $item->can(-1, CREATE, $input);
    }

    public function getSource(SelectionContext $context): SelectionSource
    {
        $target = getItemForItemtype($context->target_itemtype);
        if (!$target instanceof CommonDBTM) {
            throw new LogicException(sprintf('`%s` is not a valid itemtype.', $context->target_itemtype));
        }

        return new SelectionSource(
            itemtype: $target::class,
            label_field: $target instanceof CommonTreeDropdown ? $target::getCompleteNameField() : $target::getNameField(),
            has_entity: $target->isEntityAssign(),
            criteria: array_values(array_filter([
                Dropdown::getSelectableItemsCriteria($target),
                Dropdown::getEntityRestrictCriteria($target, $context->entities_id),
            ]))
        );
    }
}
