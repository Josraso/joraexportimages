<div class="panel">
    <div class="panel-heading">
        <i class="icon-picture"></i> {l s='Exportar imágenes originales de productos' mod='joraexportimages'}
    </div>
    <div class="panel-body">
        <p>
            {l s='Este módulo exporta únicamente las imágenes ORIGINALES de los productos (id_image.jpg), leyendo la tabla ps_image y respetando exactamente la misma estructura de carpetas que usa PrestaShop:' mod='joraexportimages'}
            <code>img/p/1/2/3/4/5/12345.jpg</code>
        </p>
        <p class="text-muted">
            {l s='No se exportan las versiones home_default, large_default, cart_default, etc. Solo la imagen original.' mod='joraexportimages'}
        </p>

        <hr>

        <form method="post" action="">
            <button type="submit" name="submitJoraCheck" value="1" class="btn btn-default">
                <i class="icon-refresh"></i> {l s='Comprobar imágenes' mod='joraexportimages'}
            </button>
        </form>

        {if $jora_stats}
            <hr>
            <table class="table" style="max-width:420px">
                <tr>
                    <td>{l s='Productos' mod='joraexportimages'}</td>
                    <td class="text-right"><strong>{$jora_stats.products|number_format:0:',':'.'}</strong></td>
                </tr>
                <tr>
                    <td>{l s='Imágenes asociadas' mod='joraexportimages'}</td>
                    <td class="text-right"><strong>{$jora_stats.total_images|number_format:0:',':'.'}</strong></td>
                </tr>
                <tr>
                    <td>{l s='Imágenes encontradas' mod='joraexportimages'}</td>
                    <td class="text-right"><strong style="color:#3d9400">{$jora_stats.found|number_format:0:',':'.'}</strong></td>
                </tr>
                <tr>
                    <td>{l s='Imágenes perdidas' mod='joraexportimages'}</td>
                    <td class="text-right">
                        <strong style="color:{if $jora_stats.missing > 0}#d63915{else}#3d9400{/if}">
                            {$jora_stats.missing|number_format:0:',':'.'}
                        </strong>
                    </td>
                </tr>
            </table>

            {if $jora_stats.missing > 0}
                <div class="alert alert-warning">
                    {l s='Se han detectado' mod='joraexportimages'} {$jora_stats.missing} {l s='id_image en la base de datos cuyo fichero original no existe en el disco. No se incluirán en el ZIP.' mod='joraexportimages'}
                </div>
            {/if}

            <form method="post" action="">
                <button type="submit" name="jora_export" value="1" class="btn btn-primary btn-lg">
                    <i class="icon-download"></i> {l s='Descargar ZIP' mod='joraexportimages'}
                </button>
            </form>
        {/if}
    </div>
</div>
