<?php
/**
 * Jora Export Images
 *
 * Exporta las imagenes ORIGINALES de productos (id_image.jpg) leyendo
 * unicamente la tabla ps_image, calculando la ruta con
 * Image::getImgFolderStatic() -tal cual hace el propio PrestaShop- y
 * empaquetandolas en un ZIP respetando la estructura img/p/1/2/3/4/5/...
 *
 * Sin pestana de menu, sin controlador de admin propio: toda la
 * configuracion vive en getContent(), como cualquier modulo sencillo.
 * Se accede desde Modulos > Export Product Images > Configurar.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JoraExportImages extends Module
{
    public function __construct()
    {
        $this->name = 'joraexportimages';
        $this->tab = 'administration';
        $this->version = '1.0.1';
        $this->author = 'Jora';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Export Product Images');
        $this->description = $this->l('Exporta las imagenes originales de los productos y las descarga en un ZIP respetando la estructura de carpetas de PrestaShop (img/p/...).');
        $this->confirmUninstall = $this->l('¿Seguro que quieres desinstalar este módulo?');

        $this->ps_versions_compliancy = [
            'min' => '1.6',
            'max' => _PS_VERSION_,
        ];
    }

    public function install()
    {
        // Por si quedara una pestaña de una version anterior del modulo,
        // la limpiamos. Esta version ya no crea ninguna.
        $this->removeLegacyTab();

        return parent::install();
    }

    public function uninstall()
    {
        $this->removeLegacyTab();

        return parent::uninstall();
    }

    protected function removeLegacyTab()
    {
        $id_tab = (int) Tab::getIdFromClassName('AdminJoraExportImages');
        if ($id_tab) {
            $tab = new Tab($id_tab);
            $tab->delete();
        }
    }

    /**
     * Pantalla de configuracion del modulo (Modulos > Configurar).
     * Aqui esta TODA la logica: comprobar imagenes y descargar el ZIP.
     */
    public function getContent()
    {
        // La descarga se sirve como fichero binario antes de pintar nada mas.
        if (Tools::isSubmit('jora_export')) {
            $this->exportZip();
            // exportZip() termina con exit, no continua.
        }

        $stats = null;
        if (Tools::isSubmit('submitJoraCheck')) {
            $stats = $this->checkImages();
        }

        return $this->renderJoraForm($stats);
    }

    protected function renderJoraForm($stats)
    {
        $this->context->smarty->assign([
            'jora_stats' => $stats,
        ]);

        return $this->display(__FILE__, 'views/templates/admin/export.tpl');
    }

    /**
     * SELECT DISTINCT id_image FROM ps_image ORDER BY id_image
     */
    protected function getImageIds()
    {
        $sql = 'SELECT DISTINCT id_image FROM ' . _DB_PREFIX_ . 'image ORDER BY id_image';
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql);

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id_image'];
        }

        return $ids;
    }

    protected function getProductsCount()
    {
        return (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT COUNT(*) FROM ' . _DB_PREFIX_ . 'product'
        );
    }

    /**
     * Ruta fisica real de la imagen original, calculada exactamente
     * igual que PrestaShop: Image::getImgFolderStatic() + id_image + .jpg
     */
    protected function getImagePath($id_image)
    {
        $folder = Image::getImgFolderStatic($id_image); // p.ej. "1/2/3/4/5/"

        return _PS_PROD_IMG_DIR_ . $folder . $id_image . '.jpg';
    }

    /**
     * Recorre solo la base de datos (ps_image) y comprueba, id_image
     * a id_image, si el fichero original existe en el disco.
     */
    protected function checkImages()
    {
        $ids = $this->getImageIds();
        $found = 0;
        $missing_ids = [];

        foreach ($ids as $id_image) {
            if (file_exists($this->getImagePath($id_image))) {
                $found++;
            } else {
                $missing_ids[] = $id_image;
            }
        }

        return [
            'products' => $this->getProductsCount(),
            'total_images' => count($ids),
            'found' => $found,
            'missing' => count($missing_ids),
            'missing_ids' => $missing_ids,
        ];
    }

    /**
     * Genera el ZIP con la estructura img/p/... y lo envia al navegador.
     */
    protected function exportZip()
    {
        if (!class_exists('ZipArchive')) {
            die('La extensión PHP "zip" (ZipArchive) no está disponible en este servidor.');
        }

        $ids = $this->getImageIds();

        $tmp_dir = _PS_MODULE_DIR_ . 'joraexportimages/tmp/';
        if (!is_dir($tmp_dir)) {
            @mkdir($tmp_dir, 0755, true);
        }

        $zip_filename = 'joraexportimages_' . date('Ymd_His') . '.zip';
        $zip_path = $tmp_dir . $zip_filename;

        $zip = new ZipArchive();
        if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            die('No se ha podido crear el archivo ZIP temporal.');
        }

        $added = 0;
        foreach ($ids as $id_image) {
            $folder = Image::getImgFolderStatic($id_image);
            $source = _PS_PROD_IMG_DIR_ . $folder . $id_image . '.jpg';

            if (file_exists($source)) {
                // Estructura interna del zip: img/p/1/2/3/4/5/12345.jpg
                $zip->addFile($source, 'img/p/' . $folder . $id_image . '.jpg');
                $added++;
            }
        }

        $zip->close();

        if ($added === 0) {
            @unlink($zip_path);
            die('No se ha encontrado ninguna imagen original que exportar.');
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zip_filename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Content-Length: ' . filesize($zip_path));
        header('Pragma: public');
        header('Cache-Control: must-revalidate');

        readfile($zip_path);

        @unlink($zip_path);
        exit;
    }
}
