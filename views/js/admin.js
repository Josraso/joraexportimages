/**
 * Export Product Images: barra de progreso de la exportación por partes y de
 * la búsqueda y borrado de imágenes huérfanas. Cada petición trabaja unos
 * segundos y devuelve el estado; se repite hasta terminar.
 *
 * @author josra
 */
(function ($) {
    'use strict';

    $(function () {
        var $app = $('#jei-app');
        if (!$app.length) {
            return;
        }
        var url = $app.data('url');
        var $export = $('#jei-export');
        var $orphans = $('#jei-orphans');
        var busy = false;

        function esc(text) {
            return $('<div>').text(text === undefined || text === null ? '' : String(text)).html();
        }

        function call(action, done, fail) {
            $.ajax({
                url: url + '&jei_ajax=1',
                type: 'POST',
                dataType: 'json',
                data: {jei_action: action},
                timeout: 120000
            }).done(function (res) {
                if (!res || !res.ok) {
                    fail(res && res.error ? res.error : 'El servidor no ha devuelto una respuesta válida.');
                    return;
                }
                done(res);
            }).fail(function (xhr, status) {
                var msg = 'Se ha cortado la comunicación con la tienda (' + (status === 'timeout' ? 'tiempo agotado' : 'código ' + xhr.status) + ').';
                if (xhr.responseText && xhr.responseText.length < 600) {
                    msg += ' ' + $('<div>').html(xhr.responseText).text();
                }
                fail(msg + ' Pulsa «Continuar» para seguir donde se quedó.');
            });
        }

        function setBar($panel, percent, text) {
            $panel.find('.jei-progress').show();
            $panel.find('.jei-progress-text').text(text);
            $panel.find('.progress-bar').css('width', percent + '%').text(percent + '%');
        }

        function showError($panel, msg) {
            $panel.find('.jei-error').removeClass('alert-success').addClass('alert-danger').text(msg).show();
            $panel.find('.progress-bar').removeClass('active');
        }

        function lock(on) {
            busy = on;
            $app.find('button').prop('disabled', on);
        }

        /* ---------------- Exportación ---------------- */

        function renderExport(st) {
            $export.find('.jei-error').hide();
            $export.find('.jei-export-continue').hide();
            if (!st || !st.exists) {
                $export.find('.jei-progress, .jei-result, .jei-export-delete').hide();
                return;
            }
            $export.find('.jei-export-delete').show();

            var rows = '';
            $.each(st.parts || [], function (i, p) {
                rows += '<tr><td>' + esc(p.label) + '</td><td class="text-right">' + esc(p.files) + '</td>'
                    + '<td class="text-right">' + esc(p.size) + '</td>'
                    + '<td class="text-right"><a class="btn btn-default" href="' + esc(p.url) + '"><i class="icon-download"></i> Descargar</a></td></tr>';
            });
            $export.find('.jei-parts').html(rows);

            if (st.done) {
                $export.find('.jei-progress').hide();
                var text = 'Exportación terminada el ' + st.finished + ': ' + st.parts.length
                    + (st.parts.length === 1 ? ' zip' : ' zips') + ' con ' + st.total_size + ' de imágenes (ocupan ' + st.disk_size + ' en el servidor hasta que los borres).';
                if (st.missing > 0) {
                    text += ' ' + st.missing + ' imágenes no estaban en el disco y no van incluidas (míralas en «Comprobar imágenes»).';
                }
                if (st.skipped > 0) {
                    text += ' ' + st.skipped + ' se borraron mientras se exportaba.';
                }
                $export.find('.jei-done-text').text(text);
                $export.find('.jei-result').show();
            } else {
                setBar($export, st.percent, 'Exportando (empezó el ' + st.started + ', zips de ' + st.part_mb + ' MB como mucho): ' + st.progress + '.');
                $export.find('.jei-done-text').text('Zips ya terminados: puedes ir descargándolos.');
                $export.find('.jei-result').toggle(st.parts.length > 0);
            }
        }

        function exportLoop(action) {
            lock(true);
            $export.find('.progress-bar').addClass('active');
            call(action, function (st) {
                renderExport(st);
                if (st.done) {
                    lock(false);
                } else {
                    exportLoop('export_step');
                }
            }, function (msg) {
                lock(false);
                showError($export, msg);
                $export.find('.jei-export-continue').show();
            });
        }

        $export.on('click', '.jei-export-start', function () {
            if (busy) {
                return;
            }
            if (jeiInitial.exportStatus && jeiInitial.exportStatus.exists
                && !confirm('Se borrarán los zips de la exportación anterior. ¿Seguir?')) {
                return;
            }
            $export.find('.jei-result').hide();
            setBar($export, 0, 'Preparando la lista de imágenes…');
            jeiInitial.exportStatus = {exists: true};
            exportLoop('export_start');
        });

        $export.on('click', '.jei-export-delete', function () {
            if (busy || !confirm('Se borrarán del servidor los zips de esta exportación. ¿Seguir?')) {
                return;
            }
            lock(true);
            call('export_delete', function (st) {
                lock(false);
                jeiInitial.exportStatus = st;
                renderExport(st);
                $export.find('.jei-error').removeClass('alert-danger').addClass('alert-success').text('Zips borrados.').show();
            }, function (msg) {
                lock(false);
                showError($export, msg);
            });
        });

        $export.on('click', '.jei-export-continue', function () {
            if (!busy) {
                exportLoop('export_step');
            }
        });

        /* ---------------- Huérfanas ---------------- */

        function renderOrphans(st) {
            $orphans.find('.jei-error').hide();
            $orphans.find('.jei-orphan-continue, .jei-orphan-delete').hide();
            if (!st || !st.exists) {
                $orphans.find('.jei-progress, .jei-result').hide();
                return;
            }
            if (!st.done) {
                setBar($orphans, st.percent, 'Buscando en img/p (empezó el ' + st.started + '): ' + st.count_txt + ' huérfanas encontradas hasta ahora (' + st.size + ').');
                $orphans.find('.jei-result').hide();
                return;
            }

            var $text = $orphans.find('.jei-done-text').removeClass('alert-success alert-info alert-warning');
            if (st.delete_done) {
                $orphans.find('.jei-progress').hide();
                $text.addClass('alert-success').text('Borradas ' + st.deleted_txt + ' imágenes huérfanas: se han liberado ' + st.deleted_size + '.'
                    + (st.failed > 0 ? ' ' + st.failed + ' no se pudieron borrar (permisos).' : ''));
                $orphans.find('.jei-sample').hide();
            } else if (st.deleting) {
                setBar($orphans, st.delete_percent, 'Borrando: ' + st.deleted_txt + ' borradas (' + st.deleted_size + ').');
                $text.addClass('alert-warning').text('El borrado se quedó a medias. Pulsa «Borrar huérfanas» para seguir.');
                $orphans.find('.jei-orphan-delete').show();
            } else {
                $orphans.find('.jei-progress').hide();
                if (st.count > 0) {
                    $text.addClass('alert-warning').text('Búsqueda del ' + st.started + ': ' + st.count_txt + ' imágenes huérfanas que ocupan ' + st.size + '.');
                    $orphans.find('.jei-orphan-delete').show();
                } else {
                    $text.addClass('alert-success').text('Búsqueda del ' + st.started + ': no hay imágenes huérfanas.');
                }
            }

            if (st.sample && st.sample.length && !st.delete_done) {
                $orphans.find('.jei-sample').text(st.sample.join('\n') + (st.more > 0 ? '\n… y ' + st.more + ' más' : '')).show();
            } else {
                $orphans.find('.jei-sample').hide();
            }
            $orphans.find('.jei-result').show();
        }

        function orphanLoop(action, again) {
            lock(true);
            $orphans.find('.progress-bar').addClass('active');
            call(action, function (st) {
                renderOrphans(st);
                var finished = action === 'orphan_delete' ? st.delete_done : st.done;
                if (finished) {
                    lock(false);
                } else {
                    orphanLoop(again, again);
                }
            }, function (msg) {
                lock(false);
                showError($orphans, msg);
                if (action === 'orphan_delete') {
                    $orphans.find('.jei-orphan-delete').show();
                } else {
                    $orphans.find('.jei-orphan-continue').show();
                }
            });
        }

        $orphans.on('click', '.jei-orphan-start', function () {
            if (!busy) {
                $orphans.find('.jei-result').hide();
                setBar($orphans, 0, 'Preparando la búsqueda…');
                orphanLoop('orphan_start', 'orphan_step');
            }
        });

        $orphans.on('click', '.jei-orphan-continue', function () {
            if (!busy) {
                orphanLoop('orphan_step', 'orphan_step');
            }
        });

        $orphans.on('click', '.jei-orphan-delete', function () {
            if (busy) {
                return;
            }
            if (!confirm('Se borrarán del disco las imágenes huérfanas encontradas. Antes de borrar cada una se vuelve a comprobar que no está en la base de datos. No se puede deshacer: ¿tienes copia de seguridad de img/p?')) {
                return;
            }
            orphanLoop('orphan_delete', 'orphan_delete');
        });

        /* ---------------- Estado al abrir la página ---------------- */

        renderExport(jeiInitial.exportStatus);
        if (jeiInitial.exportStatus && jeiInitial.exportStatus.exists && !jeiInitial.exportStatus.done) {
            $export.find('.jei-export-continue').show();
            $export.find('.progress-bar').removeClass('active');
        }
        renderOrphans(jeiInitial.orphanStatus);
        if (jeiInitial.orphanStatus && jeiInitial.orphanStatus.exists && !jeiInitial.orphanStatus.done) {
            $orphans.find('.jei-orphan-continue').show();
            $orphans.find('.progress-bar').removeClass('active');
        }
    });
})(jQuery);
