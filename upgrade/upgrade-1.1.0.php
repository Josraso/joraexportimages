<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.0: actualizador, ajustes de la exportación por partes y limpieza de la
 * carpeta tmp/ de la 1.0.x (montaba el zip dentro del módulo, en una carpeta pública).
 */
function upgrade_module_1_1_0($module)
{
    $dir = _PS_MODULE_DIR_ . $module->name . '/tmp/';
    if (is_dir($dir)) {
        Tools::deleteDirectory($dir, true);
    }

    return $module->getUpdater()->registerHooks()
        && Configuration::updateGlobalValue('JORAEXPORTIMAGES_PART_MB', 500)
        && Configuration::updateGlobalValue('JORAEXPORTIMAGES_CAT', 1)
        && Configuration::updateGlobalValue('JORAEXPORTIMAGES_MAN', 1)
        && Configuration::updateGlobalValue('JORAEXPORTIMAGES_CSV', 1);
}
