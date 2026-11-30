<div id="jei-app" data-url="{$jei_url|escape:'html':'UTF-8'}">

<div class="panel" id="jei-export">
    <div class="panel-heading">
        <i class="icon-picture"></i> Exportar imágenes originales
    </div>
    <p>
        Exporta las imágenes <strong>originales</strong> de los productos (id_image.jpg), leyendo la tabla <code>ps_image</code> y con la misma estructura de carpetas que usa PrestaShop: <code>img/p/1/2/3/4/5/12345.jpg</code>.
        No se exportan las miniaturas (home_default, large_default, cart_default…).
    </p>
    <p>
        Si ocupan más de <strong>{$jei_settings.part_mb|escape:'html':'UTF-8'} MB</strong> se reparten en varios zips (lo cambias en los ajustes de arriba).
        {if $jei_settings.cat || $jei_settings.man}También van las imágenes de {if $jei_settings.cat}categorías (img/c){/if}{if $jei_settings.cat && $jei_settings.man} y {/if}{if $jei_settings.man}marcas (img/m){/if}.{/if}
        {if $jei_settings.csv}El primer zip lleva <code>imagenes.csv</code> con la correspondencia de cada imagen.{/if}
        Puedes cerrar la página a medias: al volver, pulsa «Continuar» y sigue donde se quedó.
        Los zips se quedan en la caché de PrestaShop hasta que los borras con «Borrar zips», generas otra exportación o vacías la caché.
    </p>

    <div class="jei-error alert alert-danger" style="display:none"></div>

    <div class="jei-progress" style="display:none">
        <p class="jei-progress-text"></p>
        <div class="progress">
            <div class="progress-bar progress-bar-striped active" role="progressbar" style="width:0%">0%</div>
        </div>
    </div>

    <div class="jei-result" style="display:none">
        <div class="alert alert-success jei-done-text"></div>
        <table class="table">
            <thead>
                <tr><th>Zip</th><th class="text-right">Archivos</th><th class="text-right">Tamaño</th><th></th></tr>
            </thead>
            <tbody class="jei-parts"></tbody>
        </table>
    </div>

    <div class="panel-footer">
        <button type="button" class="btn btn-primary jei-export-start">
            <i class="process-icon-download"></i> Generar zips
        </button>
        <button type="button" class="btn btn-default jei-export-continue" style="display:none">
            <i class="process-icon-refresh"></i> Continuar
        </button>
        <button type="button" class="btn btn-danger pull-right jei-export-delete" style="display:none">
            <i class="process-icon-delete"></i> Borrar zips
        </button>
    </div>
</div>

<div class="panel" id="jei-check">
    <div class="panel-heading">
        <i class="icon-search"></i> Comprobar imágenes
    </div>
    <p>Mira, imagen a imagen, si el archivo original de cada imagen de <code>ps_image</code> está en el disco.</p>

    {if $jei_stats}
        <table class="table" style="max-width:460px">
            <tr>
                <td>Productos</td>
                <td class="text-right"><strong>{$jei_stats.products_txt|escape:'html':'UTF-8'}</strong></td>
            </tr>
            <tr>
                <td>Imágenes en la base de datos</td>
                <td class="text-right"><strong>{$jei_stats.total_images_txt|escape:'html':'UTF-8'}</strong></td>
            </tr>
            <tr>
                <td>Imágenes encontradas</td>
                <td class="text-right"><span class="badge badge-success">{$jei_stats.found_txt|escape:'html':'UTF-8'}</span></td>
            </tr>
            <tr>
                <td>Imágenes perdidas</td>
                <td class="text-right"><span class="badge {if $jei_stats.missing > 0}badge-danger{else}badge-success{/if}">{$jei_stats.missing_txt|escape:'html':'UTF-8'}</span></td>
            </tr>
        </table>

        <table class="table" style="max-width:620px">
            <thead>
                <tr><th>Para exportar</th><th class="text-right">Archivos</th><th class="text-right">Peso</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td>Imágenes de productos</td>
                    <td class="text-right">{$jei_stats.found_txt|escape:'html':'UTF-8'}</td>
                    <td class="text-right">{$jei_stats.found_size|escape:'html':'UTF-8'}</td>
                </tr>
                {if $jei_stats.cat_on}
                <tr>
                    <td>Imágenes de categorías</td>
                    <td class="text-right">{$jei_stats.cat_files_txt|escape:'html':'UTF-8'}</td>
                    <td class="text-right">{$jei_stats.cat_size|escape:'html':'UTF-8'}</td>
                </tr>
                {/if}
                {if $jei_stats.man_on}
                <tr>
                    <td>Imágenes de marcas</td>
                    <td class="text-right">{$jei_stats.man_files_txt|escape:'html':'UTF-8'}</td>
                    <td class="text-right">{$jei_stats.man_size|escape:'html':'UTF-8'}</td>
                </tr>
                {/if}
                <tr>
                    <td><strong>Total</strong></td>
                    <td class="text-right"><strong>{$jei_stats.export_files_txt|escape:'html':'UTF-8'}</strong></td>
                    <td class="text-right"><strong>{$jei_stats.export_size|escape:'html':'UTF-8'}</strong></td>
                </tr>
            </tbody>
        </table>
        {if $jei_stats.zips > 0}
            <p class="help-block">Con zips de {$jei_stats.part_mb|escape:'html':'UTF-8'} MB como mucho salen unos {$jei_stats.zips|escape:'html':'UTF-8'} zips. Necesitas ese espacio libre en el servidor mientras existan.</p>
        {/if}

        {if $jei_stats.missing > 0}
            <div class="alert alert-warning">
                Hay {$jei_stats.missing_txt|escape:'html':'UTF-8'} imágenes en la base de datos cuyo archivo original no está en el disco: en la tienda salen rotas y no van en el zip. Vuelve a subirlas desde la ficha del producto.
            </div>
            <table class="table">
                <thead>
                    <tr><th>id_image</th><th>Producto</th><th>Referencia</th><th>Archivo que falta</th></tr>
                </thead>
                <tbody>
                {foreach from=$jei_stats.missing_list item=m}
                    <tr>
                        <td>{$m.id_image|escape:'html':'UTF-8'}</td>
                        <td>
                            {if $m.exists}
                                <a href="{$m.link|escape:'html':'UTF-8'}" target="_blank">#{$m.id_product|escape:'html':'UTF-8'} {$m.name|escape:'html':'UTF-8'}</a>
                            {else}
                                #{$m.id_product|escape:'html':'UTF-8'} <span class="label label-danger">el producto ya no existe</span>
                            {/if}
                        </td>
                        <td>{$m.reference|escape:'html':'UTF-8'}</td>
                        <td><code>{$m.path|escape:'html':'UTF-8'}</code></td>
                    </tr>
                {/foreach}
                </tbody>
            </table>
            {if $jei_stats.missing_more > 0}
                <p class="help-block">Y {$jei_stats.missing_more_txt|escape:'html':'UTF-8'} más. Las tienes todas en el CSV de la exportación (columna en_el_zip = no).</p>
            {/if}
        {else}
            <div class="alert alert-success">Están todas las imágenes en el disco.</div>
        {/if}
    {/if}

    <form method="post" action="{$jei_url|escape:'html':'UTF-8'}">
        <div class="panel-footer">
            <button type="submit" name="submitJoraCheck" value="1" class="btn btn-default">
                <i class="process-icon-refresh"></i> Comprobar imágenes
            </button>
        </div>
    </form>
</div>

<div class="panel" id="jei-orphans">
    <div class="panel-heading">
        <i class="icon-trash"></i> Imágenes huérfanas
    </div>
    <p>
        Busca en <code>img/p</code> archivos de imágenes de producto (originales y miniaturas) cuyo id_image ya no está en la base de datos: restos de productos o imágenes borrados que siguen ocupando espacio.
        Solo mira archivos que estén en su carpeta (<code>1/2/3/123.jpg</code>); lo demás no lo toca.
    </p>

    <div class="jei-error alert alert-danger" style="display:none"></div>

    <div class="jei-progress" style="display:none">
        <p class="jei-progress-text"></p>
        <div class="progress">
            <div class="progress-bar progress-bar-striped active" role="progressbar" style="width:0%">0%</div>
        </div>
    </div>

    <div class="jei-result" style="display:none">
        <div class="alert jei-done-text"></div>
        <pre class="jei-sample" style="max-height:260px;overflow:auto;display:none"></pre>
    </div>

    <div class="panel-footer">
        <button type="button" class="btn btn-default jei-orphan-start">
            <i class="process-icon-search"></i> Buscar huérfanas
        </button>
        <button type="button" class="btn btn-default jei-orphan-continue" style="display:none">
            <i class="process-icon-refresh"></i> Continuar
        </button>
        <button type="button" class="btn btn-danger pull-right jei-orphan-delete" style="display:none">
            <i class="process-icon-delete"></i> Borrar huérfanas
        </button>
    </div>
</div>

</div>

<script type="text/javascript">
    var jeiInitial = {
        exportStatus: {$jei_export_json nofilter},
        orphanStatus: {$jei_orphans_json nofilter}
    };
</script>
<script type="text/javascript" src="{$jei_js|escape:'html':'UTF-8'}"></script>
