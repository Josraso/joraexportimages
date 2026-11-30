# Changelog

## 1.1.0 — 2026-11-30

- Actualizaciones desde el propio módulo y desde el gestor de módulos (PS 8.1+), con el servidor de actualizaciones de josra.
- La exportación se reparte en varios zips del tamaño que elijas en los ajustes (500 MB por defecto; puedes poner 1024 MB o lo que quieras), con barra de progreso en vivo. Ya no da error de tiempo en catálogos grandes: si se corta o cierras la página, «Continuar» sigue donde se quedó, y los zips terminados se pueden ir descargando.
- Opción de incluir las imágenes de categorías (img/c, con las miniaturas de menú) y de marcas (img/m).
- Opción de incluir `imagenes.csv` en el primer zip: producto, referencia, nombre, imagen, posición, portada, leyenda y ruta dentro del zip (se abre con Excel).
- «Comprobar imágenes» ahora dice cuántas imágenes hay para exportar y cuánto pesan (productos, categorías y marcas), cuántos zips saldrán, y lista las imágenes perdidas con su producto, referencia y enlace a la ficha.
- Botón «Borrar zips» para quitar del servidor los zips ya descargados (también se borran al generar otra exportación o al vaciar la caché).
- Nueva herramienta «Imágenes huérfanas»: busca en img/p las imágenes que ya no están en la base de datos, dice cuánto ocupan y permite borrarlas.
- Arreglo: el zip ya no se monta en la carpeta del módulo (era accesible desde la web y se quedaba ahí si el proceso se cortaba); ahora va en la caché de PrestaShop, cerrada al acceso por URL. Al actualizar se borran los restos.
- Arreglo: los errores salen como avisos del back-office con el motivo, no en una página en blanco.
- Arreglo: formularios con la dirección completa del back-office (en PS 8/9 las relativas pueden dar 404).
- Compatible con Smarty de PS 9 (sin funciones de PHP como modificadores en la plantilla).

## 1.0.1

- Versión inicial: exporta las imágenes originales de producto en un zip con la estructura img/p.
