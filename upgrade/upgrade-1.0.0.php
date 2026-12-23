<?php

/**
 * 1.0.0, for shops that installed a version before it (PrestaShop runs it once, when the module's
 * files are newer than the version it installed): the hooks, the menu's Payment > Pay.com and the
 * tables' columns of this version, and PrestaShop's combined CSS and JavaScript made again from the
 * new files. Installer::upgrade() is safe to run again.
 */

use PayCom\PrestaShop\Install\Installer;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param Module $module this module, as PrestaShop passes it
 */
function upgrade_module_1_0_0(Module $module): bool
{
    return (new Installer($module))->upgrade();
}
