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

use Glpi\Features\StateInterface;
use LogicException;

/**
 * @internal
 */
final class StateProvider extends DefaultProvider
{
    public function getSource(SelectionContext $context): SelectionSource
    {
        if (!$context->item instanceof StateInterface) {
            throw new LogicException(sprintf('`%s` does not support states.', $context->item::class));
        }

        $visibility = $context->item->getStateVisibilityCriteria();

        return parent::getSource($context)->withRestriction($visibility['LEFT JOIN'] ?? [], $visibility['WHERE']);
    }
}
