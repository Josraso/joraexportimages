<?php
/**
 * Jora Export Images
 *
 * Exporta las imágenes ORIGINALES de productos (id_image.jpg) leyendo la tabla
 * ps_image y calculando la ruta con Image::getImgFolderStatic(), igual que
 * PrestaShop, en zips por partes del tamaño que se elija y respetando la
 * estructura img/p/1/2/3/... Opcionalmente añade las imágenes de categorías y
 * marcas y un CSV con la correspondencia producto / imagen.
 *
 * Además comprueba qué imágenes faltan en el disco y busca (y borra si se
 * quiere) las imágenes huérfanas de img/p que ya no están en la base de datos.
 *
 * Sin pestaña de menú ni controlador de admin propio: todo vive en getContent()
 * (Módulos > Export Product Images > Configurar).
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/JoraexportimagesUpdater.php';
require_once dirname(__FILE__) . '/classes/JoraexportimagesZip.php';

class JoraExportImages extends Module
{
    /** Segundos de trabajo por cada petición de la barra de progreso */
    const STEP_SECONDS = 8;

    /** Tamaño de cada zip por defecto, en MB */
    const DEFAULT_PART_MB = 500;

    /** Límites del tamaño de cada zip, en MB (el formato zip no pasa de 4 GB) */
    const MIN_PART_MB = 50;
    const MAX_PART_MB = 3800;

    /** Imágenes perdidas que se listan en pantalla como mucho */
    const MISSING_LIST = 200;

    public function __construct()
    {
        $this->name = 'joraexportimages';
        $this->tab = 'administration';
        $this->version = '1.1.0';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Export Product Images');
        $this->description = $this->l('Exporta las imagenes originales de los productos y las descarga en un ZIP respetando la estructura de carpetas de PrestaShop (img/p/...).');
        $this->confirmUninstall = $this->l('¿Seguro que quieres desinstalar este módulo?');

        $this->ps_versions_compliancy = array(
            'min' => '1.6',
            'max' => _PS_VERSION_,
        );
    }

    public function install()
    {
        // Por si quedara una pestaña de una versión anterior del módulo
        $this->removeLegacyTab();

        return parent::install()
            && $this->getUpdater()->registerHooks()
            && $this->saveSettings($this->getSettings());
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();
        $this->removeLegacyTab();
        $this->removeDir($this->workDir(false));
        $this->removeDir(_PS_MODULE_DIR_ . $this->name . '/tmp/');

        foreach (array('PART_MB', 'CAT', 'MAN', 'CSV', 'UPD_TS', 'UPD_INFO', 'UPD_SU', 'UPD_LT') as $key) {
            Configuration::deleteByName('JORAEXPORTIMAGES_' . $key);
        }

        return parent::uninstall();
    }

    public function getUpdater()
    {
        return new JoraexportimagesUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    protected function removeLegacyTab()
    {
        $id_tab = (int) Tab::getIdFromClassName('AdminJoraExportImages');
        if ($id_tab) {
            $tab = new Tab($id_tab);
            $tab->delete();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Ajustes                                                             */
    /* ------------------------------------------------------------------ */

    public function getSettings()
    {
        $mb = Configuration::getGlobalValue('JORAEXPORTIMAGES_PART_MB');

        return array(
            'part_mb' => $mb === false || $mb === '' ? self::DEFAULT_PART_MB : (int) $mb,
            'cat' => $this->flag('JORAEXPORTIMAGES_CAT', 1),
            'man' => $this->flag('JORAEXPORTIMAGES_MAN', 1),
            'csv' => $this->flag('JORAEXPORTIMAGES_CSV', 1),
        );
    }

    protected function flag($key, $default)
    {
        $value = Configuration::getGlobalValue($key);

        return $value === false || $value === '' ? $default : (int) (bool) $value;
    }

    protected function saveSettings(array $s)
    {
        return Configuration::updateGlobalValue('JORAEXPORTIMAGES_PART_MB', (int) $s['part_mb'])
            && Configuration::updateGlobalValue('JORAEXPORTIMAGES_CAT', (int) $s['cat'])
            && Configuration::updateGlobalValue('JORAEXPORTIMAGES_MAN', (int) $s['man'])
            && Configuration::updateGlobalValue('JORAEXPORTIMAGES_CSV', (int) $s['csv']);
    }

    /* ------------------------------------------------------------------ */
    /* Configuración del módulo                                            */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        // Peticiones de la barra de progreso y descargas: se responden y se sale
        if (Tools::getValue('jei_ajax')) {
            $this->ajax();
        }
        $output = '';
        if (Tools::getValue('jei_download')) {
            $output .= $this->download();
        }

        $updater = $this->getUpdater();
        $output = $updater->processRequest() . $output;

        // Restos de la 1.0.x: montaba el zip dentro de la carpeta del módulo (pública)
        $this->removeDir(_PS_MODULE_DIR_ . $this->name . '/tmp/');

        if (Tools::isSubmit('submitJeiSettings')) {
            $mb = (int) Tools::getValue('JEI_PART_MB');
            if ($mb < self::MIN_PART_MB || $mb > self::MAX_PART_MB) {
                $output .= $this->displayError(sprintf('El tamaño de cada zip tiene que estar entre %d y %d MB (el formato zip no admite más de 4 GB por archivo).', self::MIN_PART_MB, self::MAX_PART_MB));
            } else {
                $this->saveSettings(array(
                    'part_mb' => $mb,
                    'cat' => (int) Tools::getValue('JEI_CAT'),
                    'man' => (int) Tools::getValue('JEI_MAN'),
                    'csv' => (int) Tools::getValue('JEI_CSV'),
                ));
                $output .= $this->displayConfirmation('Ajustes guardados.');
            }
        }

        $stats = null;
        if (Tools::isSubmit('submitJoraCheck')) {
            @set_time_limit(0);
            $stats = $this->checkImages();
        }

        $this->context->smarty->assign(array(
            'jei_stats' => $stats,
            'jei_url' => $this->configUrl(),
            'jei_js' => $this->_path . 'views/js/admin.js?v=' . $this->version,
            // En JSON desde PHP: Smarty 4/5 (PS 9) ya no deja usar funciones de PHP como modificadores
            'jei_export_json' => json_encode($this->exportStatus($this->readState('export'))),
            'jei_orphans_json' => json_encode($this->orphanStatus($this->readState('orphans'))),
            'jei_settings' => $this->getSettings(),
        ));

        $content = $this->renderSettingsForm() . $this->display(__FILE__, 'views/templates/admin/export.tpl');

        $info = $updater->getInfo();
        $panel = $updater->renderPanel();

        return !empty($info['update_available'])
            ? $output . $panel . $content
            : $output . $content . $panel;
    }

    protected function renderSettingsForm()
    {
        $switch = 'switch';
        $yesNo = array(
            array('id' => 'on', 'value' => 1, 'label' => 'Sí'),
            array('id' => 'off', 'value' => 0, 'label' => 'No'),
        );

        $fields = array(
            'form' => array(
                'legend' => array('title' => 'Ajustes de la exportación', 'icon' => 'icon-cogs'),
                'input' => array(
                    array(
                        'type' => 'text',
                        'name' => 'JEI_PART_MB',
                        'label' => 'Tamaño máximo de cada zip',
                        'suffix' => 'MB',
                        'class' => 'fixed-width-sm',
                        'desc' => sprintf('Si las imágenes ocupan más, se reparten en varios zips de este tamaño como mucho. Entre %d y %d MB (1024 MB = 1 GB).', self::MIN_PART_MB, self::MAX_PART_MB),
                    ),
                    array(
                        'type' => $switch,
                        'name' => 'JEI_CAT',
                        'label' => 'Incluir imágenes de categorías',
                        'is_bool' => true,
                        'values' => $yesNo,
                        'desc' => 'Las originales de img/c, con sus miniaturas de menú.',
                    ),
                    array(
                        'type' => $switch,
                        'name' => 'JEI_MAN',
                        'label' => 'Incluir imágenes de marcas',
                        'is_bool' => true,
                        'values' => $yesNo,
                        'desc' => 'Las originales de img/m.',
                    ),
                    array(
                        'type' => $switch,
                        'name' => 'JEI_CSV',
                        'label' => 'Incluir CSV de correspondencia',
                        'is_bool' => true,
                        'values' => $yesNo,
                        'desc' => 'imagenes.csv en el primer zip: producto, referencia, imagen, posición, portada, leyenda y ruta dentro del zip. Se abre con Excel.',
                    ),
                ),
                'submit' => array('title' => 'Guardar', 'name' => 'submitJeiSettings'),
            ),
        );

        $s = $this->getSettings();
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->table = $this->name;
        $helper->identifier = 'id_' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->configUrl(false);
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->submit_action = 'submitJeiSettings';
        $helper->tpl_vars = array(
            'fields_value' => array(
                'JEI_PART_MB' => $s['part_mb'],
                'JEI_CAT' => $s['cat'],
                'JEI_MAN' => $s['man'],
                'JEI_CSV' => $s['csv'],
            ),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        return $helper->generateForm(array($fields));
    }

    /**
     * URL completa de la configuración: en PS 8/9 una relativa o
     * AdminController::$currentIndex da 404 (la configuración va por ruta Symfony).
     */
    protected function configUrl($withToken = true)
    {
        $adminDir = defined('_PS_ADMIN_DIR_') ? basename(_PS_ADMIN_DIR_) . '/' : '';

        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . $adminDir
            . 'index.php?controller=AdminModules&configure=' . $this->name
            . ($withToken ? '&token=' . Tools::getAdminTokenLite('AdminModules') : '');
    }

    /* ------------------------------------------------------------------ */
    /* Datos de la base de datos                                           */
    /* ------------------------------------------------------------------ */

    protected function idLang()
    {
        return (int) Configuration::get('PS_LANG_DEFAULT');
    }

    protected function idShop()
    {
        $id = (int) Configuration::get('PS_SHOP_DEFAULT');

        return $id ? $id : (int) $this->context->shop->id;
    }

    /** Todas las imágenes de producto, con su producto, referencia, nombre y leyenda */
    protected function getProductImages()
    {
        $sql = 'SELECT i.`id_image`, i.`id_product`, i.`position`, i.`cover`, p.`reference`, pl.`name`, il.`legend`
            FROM `' . _DB_PREFIX_ . 'image` i
            LEFT JOIN `' . _DB_PREFIX_ . 'product` p ON p.`id_product` = i.`id_product`
            LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.`id_product` = i.`id_product` AND pl.`id_lang` = ' . $this->idLang() . ' AND pl.`id_shop` = ' . $this->idShop() . '
            LEFT JOIN `' . _DB_PREFIX_ . 'image_lang` il ON il.`id_image` = i.`id_image` AND il.`id_lang` = ' . $this->idLang() . '
            ORDER BY i.`id_product`, i.`position`, i.`id_image`';
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql);

        return is_array($rows) ? $rows : array();
    }

    /** id_image => true, para buscar rápido */
    protected function getImageIdSet()
    {
        $set = array();
        $rows = Db::getInstance()->executeS('SELECT `id_image` FROM `' . _DB_PREFIX_ . 'image`');
        foreach (is_array($rows) ? $rows : array() as $row) {
            $set[(int) $row['id_image']] = true;
        }

        return $set;
    }

    protected function getCategoryRows()
    {
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS('SELECT c.`id_category` AS id, cl.`name`
            FROM `' . _DB_PREFIX_ . 'category` c
            LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.`id_category` = c.`id_category` AND cl.`id_lang` = ' . $this->idLang() . ' AND cl.`id_shop` = ' . $this->idShop() . '
            ORDER BY c.`id_category`');

        return is_array($rows) ? $rows : array();
    }

    protected function getManufacturerRows()
    {
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS('SELECT `id_manufacturer` AS id, `name` FROM `' . _DB_PREFIX_ . 'manufacturer` ORDER BY `id_manufacturer`');

        return is_array($rows) ? $rows : array();
    }

    protected function getProductsCount()
    {
        return (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product`'
        );
    }

    /**
     * Ruta física de la imagen original, calculada igual que PrestaShop:
     * Image::getImgFolderStatic() + id_image + .jpg
     */
    protected function getImagePath($id_image)
    {
        return _PS_PROD_IMG_DIR_ . Image::getImgFolderStatic($id_image) . (int) $id_image . '.jpg';
    }

    protected function productLink($id_product)
    {
        $id_product = (int) $id_product;
        if (version_compare(_PS_VERSION_, '1.7.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminProducts', true, array('id_product' => $id_product), array('id_product' => $id_product, 'updateproduct' => 1));
        }

        return $this->context->link->getAdminLink('AdminProducts') . '&id_product=' . $id_product . '&updateproduct';
    }

    /**
     * Recorre ps_image y comprueba, imagen a imagen, si el original existe en el disco.
     */
    protected function checkImages()
    {
        $rows = $this->getProductImages();
        $found = 0;
        $foundBytes = 0;
        $missing = array();
        $missingCount = 0;

        foreach ($rows as $row) {
            $path = $this->getImagePath($row['id_image']);
            if (file_exists($path)) {
                ++$found;
                $foundBytes += (int) @filesize($path);
                continue;
            }
            ++$missingCount;
            if (count($missing) < self::MISSING_LIST) {
                $missing[] = array(
                    'id_image' => (int) $row['id_image'],
                    'id_product' => (int) $row['id_product'],
                    'reference' => (string) $row['reference'],
                    'name' => $row['name'] !== null ? (string) $row['name'] : '',
                    'exists' => $row['reference'] !== null,
                    'path' => 'img/p/' . Image::getImgFolderStatic($row['id_image']) . (int) $row['id_image'] . '.jpg',
                    'link' => $row['reference'] !== null ? $this->productLink($row['id_product']) : '',
                );
            }
        }

        // Lo que iría en la exportación con los ajustes actuales
        $s = $this->getSettings();
        $catItems = array();
        $manItems = array();
        $csv = array();
        if ($s['cat']) {
            $this->addSimpleImages($catItems, $csv, $this->getCategoryRows(), 'categoria', _PS_CAT_IMG_DIR_, 'img/c/', true);
        }
        if ($s['man']) {
            $this->addSimpleImages($manItems, $csv, $this->getManufacturerRows(), 'marca', _PS_MANU_IMG_DIR_, 'img/m/', false);
        }
        $catBytes = 0;
        foreach ($catItems as $item) {
            $catBytes += $item[2];
        }
        $manBytes = 0;
        foreach ($manItems as $item) {
            $manBytes += $item[2];
        }
        $exportFiles = $found + count($catItems) + count($manItems);
        $exportBytes = $foundBytes + $catBytes + $manBytes;
        $limit = (int) $s['part_mb'] * 1048576;

        $stats = array(
            'products' => $this->getProductsCount(),
            'total_images' => count($rows),
            'found' => $found,
            'missing' => $missingCount,
            'missing_list' => $missing,
            'missing_more' => $missingCount - count($missing),
            'cat_on' => (bool) $s['cat'],
            'man_on' => (bool) $s['man'],
            'cat_files' => count($catItems),
            'man_files' => count($manItems),
            'export_files' => $exportFiles,
            'found_size' => $this->formatBytes($foundBytes),
            'cat_size' => $this->formatBytes($catBytes),
            'man_size' => $this->formatBytes($manBytes),
            'export_size' => $this->formatBytes($exportBytes),
            'zips' => $exportBytes > 0 ? max(1, (int) ceil($exportBytes / $limit)) : 0,
            'part_mb' => (int) $s['part_mb'],
        );
        // Números ya formateados: Smarty 4/5 (PS 9) no deja usar number_format como modificador
        foreach (array('products', 'total_images', 'found', 'missing', 'missing_more', 'cat_files', 'man_files', 'export_files') as $key) {
            $stats[$key . '_txt'] = number_format($stats[$key], 0, ',', '.');
        }

        return $stats;
    }

    /* ------------------------------------------------------------------ */
    /* Carpeta de trabajo                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Carpeta de trabajo en la caché de PrestaShop, cerrada al acceso por URL.
     */
    protected function workDir($create = true)
    {
        $dir = _PS_CACHE_DIR_ . 'joraexportimages/';
        if ($create && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if ($create && is_dir($dir)) {
            if (!file_exists($dir . '.htaccess')) {
                @file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
            }
            if (!file_exists($dir . 'index.php')) {
                @copy(dirname(__FILE__) . '/index.php', $dir . 'index.php');
            }
        }

        return $dir;
    }

    protected function jobDir($job)
    {
        return $this->workDir() . $job . '/';
    }

    protected function readState($job)
    {
        $file = $this->workDir(false) . $job . '/state.json';
        if (!file_exists($file)) {
            return null;
        }
        $state = json_decode((string) Tools::file_get_contents($file), true);

        return is_array($state) ? $state : null;
    }

    protected function writeState($job, array $state)
    {
        $file = $this->jobDir($job) . 'state.json';
        if (@file_put_contents($file . '.tmp', json_encode($state)) === false || !@rename($file . '.tmp', $file)) {
            throw new Exception('No se puede guardar el progreso en ' . dirname($file) . ' (permisos o espacio en disco).');
        }
    }

    protected function startJob($job)
    {
        $dir = $this->workDir() . $job . '/';
        $this->removeDir($dir);
        if (!@mkdir($dir, 0755, true)) {
            throw new Exception('No se puede crear la carpeta ' . $dir . ' (permisos de la caché de PrestaShop).');
        }

        return $dir;
    }

    protected function removeDir($dir)
    {
        if ($dir && is_dir($dir)) {
            Tools::deleteDirectory($dir, true);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Peticiones de la barra de progreso                                  */
    /* ------------------------------------------------------------------ */

    protected function ajax()
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        try {
            switch ((string) Tools::getValue('jei_action')) {
                case 'export_start':
                    $result = $this->exportStatus($this->exportStart());
                    break;
                case 'export_step':
                    $result = $this->exportStatus($this->exportStep());
                    break;
                case 'export_delete':
                    $this->removeDir($this->workDir(false) . 'export/');
                    $result = array('ok' => true, 'exists' => false);
                    break;
                case 'orphan_start':
                    $result = $this->orphanStatus($this->orphanStart());
                    break;
                case 'orphan_step':
                    $result = $this->orphanStatus($this->orphanStep());
                    break;
                case 'orphan_delete':
                    $result = $this->orphanStatus($this->orphanDelete());
                    break;
                default:
                    $result = array('ok' => false, 'error' => 'Acción desconocida.');
            }
        } catch (Exception $e) {
            $result = array('ok' => false, 'error' => $e->getMessage());
        }

        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($result);
        exit;
    }

    /* ------------------------------------------------------------------ */
    /* Exportación por partes                                              */
    /* ------------------------------------------------------------------ */

    protected function exportStart()
    {
        $dir = $this->startJob('export');
        $s = $this->getSettings();

        $items = array();
        $csv = array(array('tipo', 'id', 'referencia', 'nombre', 'id_image', 'posicion', 'portada', 'leyenda', 'archivo_en_zip', 'en_el_zip'));
        $missing = 0;
        $images = 0;

        foreach ($this->getProductImages() as $row) {
            $id = (int) $row['id_image'];
            $folder = Image::getImgFolderStatic($id);
            $src = _PS_PROD_IMG_DIR_ . $folder . $id . '.jpg';
            $name = 'img/p/' . $folder . $id . '.jpg';
            $exists = file_exists($src);
            if ($exists) {
                $items[] = array($src, $name, (int) @filesize($src));
                ++$images;
            } else {
                ++$missing;
            }
            $csv[] = array('producto', (int) $row['id_product'], (string) $row['reference'], (string) $row['name'], $id,
                (int) $row['position'], (int) $row['cover'] ? 1 : 0, (string) $row['legend'], $name, $exists ? 'si' : 'no');
        }

        if ($s['cat']) {
            $images += $this->addSimpleImages($items, $csv, $this->getCategoryRows(), 'categoria', _PS_CAT_IMG_DIR_, 'img/c/', true);
        }
        if ($s['man']) {
            $images += $this->addSimpleImages($items, $csv, $this->getManufacturerRows(), 'marca', _PS_MANU_IMG_DIR_, 'img/m/', false);
        }

        if (!$images) {
            $this->removeDir($dir);
            throw new Exception('No se ha encontrado ninguna imagen original que exportar en el disco. Usa «Comprobar imágenes» para ver cuáles faltan.');
        }

        if ($s['csv']) {
            $fp = @fopen($dir . 'imagenes.csv', 'wb');
            if (!$fp) {
                throw new Exception('No se puede crear el CSV en ' . $dir . ' (permisos o espacio en disco).');
            }
            fwrite($fp, "\xEF\xBB\xBF");
            foreach ($csv as $line) {
                fputcsv($fp, $line, ';', '"', '\\');
            }
            fclose($fp);
            array_unshift($items, array($dir . 'imagenes.csv', 'imagenes.csv', (int) filesize($dir . 'imagenes.csv')));
        }

        $total = 0;
        foreach ($items as $item) {
            $total += $item[2];
        }

        if (@file_put_contents($dir . 'items.json', json_encode($items)) === false) {
            throw new Exception('No se puede guardar la lista de imágenes en ' . $dir . ' (permisos o espacio en disco).');
        }

        $state = array(
            'started' => time(),
            'limit' => (int) $s['part_mb'] * 1048576,
            'part_mb' => (int) $s['part_mb'],
            'index' => 0,
            'total' => count($items),
            'bytes_done' => 0,
            'bytes_total' => $total,
            'part' => 1,
            'offset' => 0,
            'entries' => array(),
            'central' => 22,
            'parts' => array(),
            'missing' => $missing,
            'skipped' => 0,
            'done' => false,
            'finished' => 0,
        );
        $this->writeState('export', $state);

        return $state;
    }

    /**
     * Categorías y marcas: id.jpg y, en categorías, las miniaturas de menú (id-N_thumb.jpg).
     */
    protected function addSimpleImages(array &$items, array &$csv, array $rows, $type, $dir, $prefix, $thumbs)
    {
        $count = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $files = array();
            if (file_exists($dir . $id . '.jpg')) {
                $files[] = $id . '.jpg';
            }
            if ($thumbs) {
                foreach (glob($dir . $id . '-*_thumb.jpg') ?: array() as $thumb) {
                    if (preg_match('/^' . $id . '-[0-9]+_thumb\.jpg$/', basename($thumb))) {
                        $files[] = basename($thumb);
                    }
                }
            }
            foreach ($files as $file) {
                $items[] = array($dir . $file, $prefix . $file, (int) @filesize($dir . $file));
                $csv[] = array($type, $id, '', (string) $row['name'], '', '', '', '', $prefix . $file, 'si');
                ++$count;
            }
        }

        return $count;
    }

    protected function exportStep()
    {
        $state = $this->readState('export');
        if (!$state) {
            throw new Exception('No hay ninguna exportación en marcha (puede que se haya vaciado la caché de PrestaShop). Vuelve a generarla.');
        }
        if (!empty($state['done'])) {
            return $state;
        }

        $dir = $this->jobDir('export');
        $items = json_decode((string) Tools::file_get_contents($dir . 'items.json'), true);
        if (!is_array($items)) {
            throw new Exception('Se ha perdido la lista de imágenes de la exportación (¿se vació la caché?). Vuelve a generarla.');
        }

        $zip = new JoraexportimagesZip();
        $opened = $zip->open($dir . 'parte-' . $state['part'] . '.zip', $state['offset'], $state['entries']);
        if ($opened !== true) {
            throw new Exception($opened);
        }

        $start = microtime(true);
        $error = '';
        while ($state['index'] < $state['total']) {
            $item = $items[$state['index']];
            if (!file_exists($item[0])) {
                // Se borró mientras tanto
                ++$state['skipped'];
                ++$state['index'];
                continue;
            }
            $size = (int) @filesize($item[0]);
            $extra = JoraexportimagesZip::overhead($item[1]);
            if ($zip->entries
                && ($zip->offset + $state['central'] + $size + $extra > $state['limit']
                    || count($zip->entries) >= JoraexportimagesZip::MAX_ENTRIES
                    || $zip->offset + $state['central'] + $size + $extra > JoraexportimagesZip::MAX_BYTES)) {
                $error = $this->closePart($zip, $state);
                if ($error !== '') {
                    break;
                }
                ++$state['part'];
                $opened = $zip->open($dir . 'parte-' . $state['part'] . '.zip', 0, array());
                if ($opened !== true) {
                    $error = $opened;
                    break;
                }
            }

            $added = $zip->addFile($item[0], $item[1]);
            if ($added !== true) {
                $error = $added;
                break;
            }
            $state['central'] += 46 + strlen($item[1]);
            $state['bytes_done'] += $size;
            ++$state['index'];

            if (microtime(true) - $start > self::STEP_SECONDS) {
                break;
            }
        }

        if ($error === '' && $state['index'] >= $state['total']) {
            $error = $this->closePart($zip, $state);
            if ($error === '') {
                $state['done'] = true;
                $state['finished'] = time();
                @unlink($dir . 'items.json');
                @unlink($dir . 'imagenes.csv');
            }
        }

        $state['offset'] = $zip->offset;
        $state['entries'] = $zip->entries;
        $zip->close();
        $this->writeState('export', $state);

        if ($error !== '') {
            throw new Exception($error . ' Puedes pulsar «Continuar» cuando lo arregles: seguirá donde se quedó.');
        }

        return $state;
    }

    /** Escribe el índice de la parte actual y la apunta como terminada */
    protected function closePart(JoraexportimagesZip $zip, array &$state)
    {
        $result = $zip->finish();
        if ($result !== true) {
            return $result;
        }
        $state['parts'][] = array((int) $state['part'], (int) $zip->offset, count($zip->entries));
        $zip->close();
        $state['offset'] = 0;
        $state['entries'] = array();
        $state['central'] = 22;
        $zip->offset = 0;
        $zip->entries = array();

        return '';
    }

    /** Lo que necesitan la plantilla y la barra de progreso */
    protected function exportStatus($state)
    {
        if (!$state) {
            return array('ok' => true, 'exists' => false);
        }
        $count = count($state['parts']);
        $parts = array();
        foreach ($state['parts'] as $p) {
            $parts[] = array(
                'n' => $p[0],
                'size' => $this->formatBytes($p[1]),
                'files' => number_format($p[2], 0, ',', '.'),
                'url' => $this->configUrl() . '&jei_download=export&jei_part=' . $p[0],
                'label' => !empty($state['done']) ? sprintf('Parte %d de %d', $p[0], $count) : sprintf('Parte %d', $p[0]),
            );
        }
        $percent = $state['bytes_total'] > 0 ? floor($state['bytes_done'] * 100 / $state['bytes_total']) : 100;

        return array(
            'ok' => true,
            'exists' => true,
            'done' => !empty($state['done']),
            'percent' => (int) min(100, $percent),
            'progress' => sprintf(
                '%s de %s archivos (%s de %s)',
                number_format($state['index'], 0, ',', '.'),
                number_format($state['total'], 0, ',', '.'),
                $this->formatBytes($state['bytes_done']),
                $this->formatBytes($state['bytes_total'])
            ),
            'started' => $this->formatDate($state['started']),
            'finished' => !empty($state['finished']) ? $this->formatDate($state['finished']) : '',
            'part_mb' => (int) $state['part_mb'],
            'missing' => (int) $state['missing'],
            'skipped' => (int) $state['skipped'],
            'total_size' => $this->formatBytes($state['bytes_total']),
            'disk_size' => $this->formatBytes($this->dirSize($this->workDir(false) . 'export/')),
            'parts' => $parts,
        );
    }

    /**
     * Descarga de una parte terminada. Si no existe, devuelve el error para mostrarlo.
     */
    protected function download()
    {
        $state = $this->readState('export');
        $part = (int) Tools::getValue('jei_part');
        $found = null;
        foreach ($state ? $state['parts'] : array() as $p) {
            if ($p[0] === $part) {
                $found = $p;
            }
        }
        $file = $this->workDir(false) . 'export/parte-' . $part . '.zip';
        if (!$found || !file_exists($file)) {
            return $this->displayError('Ese zip ya no existe: se borra al generar una exportación nueva o al vaciar la caché de PrestaShop. Vuelve a generar la exportación.');
        }

        $name = 'joraexportimages_' . date('Ymd_Hi', (int) $state['started'])
            . (!empty($state['done']) ? '_parte-' . $part . '-de-' . count($state['parts']) : '_parte-' . $part) . '.zip';

        @set_time_limit(0);
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Transfer-Encoding: binary');
        header('Content-Length: ' . filesize($file));
        header('Pragma: public');
        header('Cache-Control: must-revalidate');
        readfile($file);
        exit;
    }

    /* ------------------------------------------------------------------ */
    /* Imágenes huérfanas de img/p                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Prepara la búsqueda: una tarea por cada carpeta de segundo nivel de img/p
     * (img/p/1/2 con todo lo que tenga dentro) y por los archivos sueltos de
     * cada carpeta de primer nivel (img/p/1/1.jpg).
     */
    protected function orphanStart()
    {
        $this->startJob('orphans');
        $base = _PS_PROD_IMG_DIR_;
        $chunks = array();
        foreach ($this->numericDirs($base) as $d1) {
            $chunks[] = $d1;
            foreach ($this->numericDirs($base . $d1 . '/') as $d2) {
                $chunks[] = $d1 . '/' . $d2;
            }
        }

        $state = array(
            'started' => time(),
            'chunks' => $chunks,
            'index' => 0,
            'count' => 0,
            'bytes' => 0,
            'done' => false,
            'deleted' => 0,
            'deleted_bytes' => 0,
            'delete_pos' => 0,
            'delete_done' => false,
            'failed' => 0,
        );
        @file_put_contents($this->jobDir('orphans') . 'list.txt', '');
        $this->writeState('orphans', $state);

        return $state;
    }

    protected function numericDirs($dir)
    {
        $list = array();
        foreach (@scandir($dir) ?: array() as $name) {
            if (ctype_digit($name) && is_dir($dir . $name)) {
                $list[] = $name;
            }
        }
        sort($list, SORT_NUMERIC);

        return $list;
    }

    protected function orphanStep()
    {
        $state = $this->readState('orphans');
        if (!$state) {
            throw new Exception('No hay ninguna búsqueda en marcha (puede que se haya vaciado la caché). Vuelve a buscar.');
        }
        if (!empty($state['done'])) {
            return $state;
        }

        $ids = $this->getImageIdSet();
        $base = _PS_PROD_IMG_DIR_;
        $out = @fopen($this->jobDir('orphans') . 'list.txt', 'ab');
        if (!$out) {
            throw new Exception('No se puede escribir la lista de huérfanas en la caché de PrestaShop (permisos o espacio en disco).');
        }
        $start = microtime(true);

        while ($state['index'] < count($state['chunks'])) {
            $chunk = $state['chunks'][$state['index']];
            $dir = $base . $chunk . '/';
            $files = array();
            if (strpos($chunk, '/') === false) {
                // Primer nivel: solo los archivos sueltos
                foreach (@scandir($dir) ?: array() as $name) {
                    if (is_file($dir . $name)) {
                        $files[] = $chunk . '/' . $name;
                    }
                }
            } elseif (is_dir($dir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $item) {
                    if ($item->isFile()) {
                        $files[] = str_replace('\\', '/', substr($item->getPathname(), strlen($base)));
                    }
                }
            }

            foreach ($files as $rel) {
                $id = $this->orphanId($rel);
                if ($id !== null && !isset($ids[$id])) {
                    $size = (int) @filesize($base . $rel);
                    fwrite($out, $rel . "\t" . $size . "\n");
                    ++$state['count'];
                    $state['bytes'] += $size;
                }
            }
            ++$state['index'];

            if (microtime(true) - $start > self::STEP_SECONDS) {
                break;
            }
        }
        fclose($out);

        if ($state['index'] >= count($state['chunks'])) {
            $state['done'] = true;
            $state['finished'] = time();
        }
        $this->writeState('orphans', $state);

        return $state;
    }

    /**
     * id_image de un archivo de imagen de producto (1/2/3/123.jpg, 123-home_default.webp…),
     * o null si no es una imagen de producto (index.php, fileType…) o no está en su carpeta.
     */
    protected function orphanId($rel)
    {
        if (strpos($rel, '..') !== false
            || !preg_match('#^((?:[0-9]/)+)([0-9]+)(-[A-Za-z0-9_]+)?(2x)?\.(jpe?g|png|gif|webp|avif)$#i', $rel, $m)) {
            return null;
        }
        // Solo si está en la carpeta que le toca (1/2/3/123.jpg): si no, no es nuestra
        if ($m[1] !== implode('/', str_split($m[2])) . '/') {
            return null;
        }

        return (int) $m[2];
    }

    protected function orphanDelete()
    {
        $state = $this->readState('orphans');
        if (!$state || empty($state['done'])) {
            throw new Exception('Primero hay que terminar de buscar las huérfanas.');
        }
        if (!empty($state['delete_done'])) {
            return $state;
        }

        $lines = @file($this->jobDir('orphans') . 'list.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            throw new Exception('Se ha perdido la lista de huérfanas (¿se vació la caché?). Vuelve a buscar.');
        }

        // Se vuelve a mirar la base de datos: si alguien ha subido imágenes mientras tanto, no se tocan
        $ids = $this->getImageIdSet();
        $base = _PS_PROD_IMG_DIR_;
        $start = microtime(true);
        $total = count($lines);

        while ($state['delete_pos'] < $total) {
            $parts = explode("\t", $lines[$state['delete_pos']]);
            ++$state['delete_pos'];
            $rel = $parts[0];
            $id = $this->orphanId($rel);
            if ($id === null || isset($ids[$id]) || !is_file($base . $rel)) {
                continue;
            }
            $size = (int) @filesize($base . $rel);
            if (@unlink($base . $rel)) {
                ++$state['deleted'];
                $state['deleted_bytes'] += $size;
            } else {
                ++$state['failed'];
            }
            if (microtime(true) - $start > self::STEP_SECONDS) {
                break;
            }
        }

        if ($state['delete_pos'] >= $total) {
            $state['delete_done'] = true;
        }
        $this->writeState('orphans', $state);

        return $state;
    }

    protected function orphanStatus($state)
    {
        if (!$state) {
            return array('ok' => true, 'exists' => false);
        }
        $chunks = count($state['chunks']);
        $sample = array();
        if (!empty($state['done'])) {
            $fp = @fopen($this->workDir(false) . 'orphans/list.txt', 'rb');
            while ($fp && count($sample) < 30 && ($line = fgets($fp)) !== false) {
                $parts = explode("\t", trim($line));
                $sample[] = 'img/p/' . $parts[0] . (isset($parts[1]) ? ' (' . $this->formatBytes($parts[1]) . ')' : '');
            }
            if ($fp) {
                fclose($fp);
            }
        }
        $deleting = !empty($state['delete_pos']) || !empty($state['delete_done']);

        return array(
            'ok' => true,
            'exists' => true,
            'done' => !empty($state['done']),
            'percent' => $chunks ? (int) floor($state['index'] * 100 / $chunks) : 100,
            'count' => (int) $state['count'],
            'count_txt' => number_format($state['count'], 0, ',', '.'),
            'size' => $this->formatBytes($state['bytes']),
            'started' => $this->formatDate($state['started']),
            'sample' => $sample,
            'more' => max(0, $state['count'] - count($sample)),
            'deleting' => $deleting,
            'delete_done' => !empty($state['delete_done']),
            'delete_percent' => $state['count'] ? (int) min(100, floor($state['delete_pos'] * 100 / $state['count'])) : 100,
            'deleted_txt' => number_format($state['deleted'], 0, ',', '.'),
            'deleted_size' => $this->formatBytes($state['deleted_bytes']),
            'failed' => (int) $state['failed'],
        );
    }

    /* ------------------------------------------------------------------ */
    /* Utilidades                                                          */
    /* ------------------------------------------------------------------ */

    protected function dirSize($dir)
    {
        $size = 0;
        foreach (glob($dir . '*.zip') ?: array() as $file) {
            $size += (float) @filesize($file);
        }

        return $size;
    }

    protected function formatBytes($bytes)
    {
        $bytes = (float) $bytes;
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        }

        return number_format($bytes, 0, ',', '.') . ' bytes';
    }

    protected function formatDate($ts)
    {
        $date = new DateTime('@' . (int) $ts);
        $date->setTimezone(new DateTimeZone('Europe/Madrid'));

        return $date->format('d/m/Y H:i');
    }
}
