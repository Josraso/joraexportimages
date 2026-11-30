<?php
/**
 * Escritura de zips por partes, sin compresión (las imágenes ya van comprimidas).
 *
 * Se va añadiendo al final del archivo en cada petición, sin reescribir lo ya
 * escrito (ZipArchive copia el zip entero cada vez que se cierra, y con zips
 * de 1 GB eso no acaba nunca). El estado (posición y entradas) lo guarda quien
 * lo usa entre petición y petición.
 *
 * Límites del formato zip clásico: 65.535 archivos y 4 GB por zip; quien lo
 * usa corta la parte antes de llegar.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class JoraexportimagesZip
{
    /** Máximo de archivos por zip (el límite del formato es 65.535) */
    const MAX_ENTRIES = 65000;

    /** Máximo de bytes por zip (el límite del formato es 4 GB) */
    const MAX_BYTES = 4000000000;

    /** @var resource */
    protected $fh;

    /** @var int posición donde empieza la siguiente entrada */
    public $offset = 0;

    /** @var array entradas ya escritas: [nombre, crc, tamaño, posición, hora, fecha] */
    public $entries = array();

    /**
     * Abre (o crea) el zip y lo deja en la posición guardada: si una petición
     * anterior se cortó a medio escribir un archivo, se descarta lo que sobra.
     *
     * @return true|string
     */
    public function open($file, $offset, array $entries)
    {
        $this->fh = @fopen($file, file_exists($file) ? 'r+b' : 'w+b');
        if (!$this->fh) {
            return 'No se puede escribir en ' . $file . ' (permisos o espacio en disco).';
        }
        $this->offset = (int) $offset;
        $this->entries = $entries;
        ftruncate($this->fh, $this->offset);
        fseek($this->fh, $this->offset);

        return true;
    }

    /**
     * Añade un archivo del disco con el nombre indicado dentro del zip.
     *
     * @return true|string
     */
    public function addFile($source, $name)
    {
        $size = @filesize($source);
        $in = @fopen($source, 'rb');
        if ($size === false || !$in) {
            return 'No se puede leer ' . $source . '.';
        }
        $crc = hexdec(hash_file('crc32b', $source));
        list($time, $date) = $this->dosTime((int) @filemtime($source));

        $header = $this->localHeader($name, $crc, $size, $time, $date);
        if (fwrite($this->fh, $header) !== strlen($header)) {
            fclose($in);

            return 'No se pudo escribir en el zip (espacio en disco).';
        }
        $copied = stream_copy_to_stream($in, $this->fh);
        fclose($in);
        if ($copied !== $size) {
            return 'No se pudo copiar ' . $source . ' al zip (espacio en disco o el archivo cambió mientras se copiaba).';
        }

        $this->entries[] = array($name, $crc, $size, $this->offset, $time, $date);
        $this->offset += strlen($header) + $size;

        return true;
    }

    /**
     * Cierra el zip escribiendo su índice. Después ya no se le puede añadir nada.
     *
     * @return true|string
     */
    public function finish()
    {
        $central = '';
        foreach ($this->entries as $e) {
            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, 0x0800, 0, $e[4], $e[5], $e[1], $e[2], $e[2],
                strlen($e[0]), 0, 0, 0, 0, 32, $e[3]
            ) . $e[0];
        }
        $count = count($this->entries);
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $this->offset, 0);
        $data = $central . $end;
        if (fwrite($this->fh, $data) !== strlen($data)) {
            return 'No se pudo terminar el zip (espacio en disco).';
        }
        $this->offset += strlen($data);

        return true;
    }

    public function close()
    {
        if ($this->fh) {
            fflush($this->fh);
            fclose($this->fh);
            $this->fh = null;
        }
    }

    /** Bytes que ocupa la cabecera de un archivo (para calcular el tamaño del zip) */
    public static function overhead($name)
    {
        // cabecera local (30) + entrada en el índice (46) + el nombre dos veces
        return 76 + 2 * strlen($name);
    }

    protected function localHeader($name, $crc, $size, $time, $date)
    {
        return pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen($name), 0) . $name;
    }

    protected function dosTime($ts)
    {
        if ($ts <= 0) {
            $ts = time();
        }
        $d = getdate($ts);
        if ($d['year'] < 1980) {
            return array(0, (0 << 9) | (1 << 5) | 1);
        }

        return array(
            ($d['hours'] << 11) | ($d['minutes'] << 5) | ($d['seconds'] >> 1),
            (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'],
        );
    }
}
