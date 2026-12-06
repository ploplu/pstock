<?php
declare(strict_types=1);

/*
 * Zip files without the PHP zip extension (not enabled in XAMPP by default): a reader for backups that are
 * restored and a writer for backups that are created. Only "stored" and "deflated" entries are supported.
 */

/**
 * Minimal read-only zip reader: reads the central directory and extracts single entries
 * (stored or deflated, zip64 aware) without loading the whole archive.
 */
final class ZipReader
{
    /** @var resource */
    private $fh;
    private array $entries = [];

    public function __construct(string $path)
    {
        $this->fh = fopen($path, 'rb');
        $size = (int)filesize($path);
        if (!$this->fh || $size < 22) {
            throw new RuntimeException('The file is not a zip archive.');
        }
        $tailLen = min($size, 65557);
        fseek($this->fh, $size - $tailLen);
        $tail = fread($this->fh, $tailLen);
        $pos = strrpos($tail, "PK\x05\x06");
        if ($pos === false) {
            throw new RuntimeException('The file is not a zip archive.');
        }
        $eocd = unpack('Vsig/vdisk/vcdDisk/vnumDisk/vnum/VcdSize/VcdOffset', substr($tail, $pos, 20));
        $cdOffset = $eocd['cdOffset'];
        $cdSize = $eocd['cdSize'];
        if (($cdOffset === 0xFFFFFFFF || $eocd['num'] === 0xFFFF) && $pos >= 20 && substr($tail, $pos - 20, 4) === "PK\x06\x07") {
            $loc = unpack('Vsig/Vdisk/Poffset', substr($tail, $pos - 20, 16));
            fseek($this->fh, $loc['offset']);
            $z = unpack('Vsig/Psize/vmade/vneed/Vdisk/VcdDisk/PnumDisk/Pnum/PcdSize/PcdOffset', fread($this->fh, 56));
            $cdOffset = $z['cdOffset'];
            $cdSize = $z['cdSize'];
        }
        fseek($this->fh, $cdOffset);
        $cd = $cdSize > 0 ? fread($this->fh, $cdSize) : '';
        $p = 0;
        while ($p + 46 <= strlen($cd) && substr($cd, $p, 4) === "PK\x01\x02") {
            $e = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/Voffset', substr($cd, $p, 46));
            $name = substr($cd, $p + 46, $e['nameLen']);
            $extra = substr($cd, $p + 46 + $e['nameLen'], $e['extraLen']);
            // zip64 extended information: only the fields that are 0xFFFFFFFF are present, in this order
            $x = 0;
            while ($x + 4 <= strlen($extra)) {
                $h = unpack('vid/vlen', substr($extra, $x, 4));
                if ($h['id'] === 0x0001) {
                    $data = substr($extra, $x + 4, $h['len']);
                    $o = 0;
                    foreach (['usize', 'csize', 'offset'] as $k) {
                        if ($e[$k] === 0xFFFFFFFF && $o + 8 <= strlen($data)) {
                            $e[$k] = unpack('P', substr($data, $o, 8))[1];
                            $o += 8;
                        }
                    }
                }
                $x += 4 + $h['len'];
            }
            // Windows tools (e.g. PowerShell 5 Compress-Archive) write "\" as path separator
            $this->entries[str_replace('\\', '/', $name)] = ['method' => $e['method'], 'csize' => $e['csize'], 'usize' => $e['usize'], 'offset' => $e['offset']];
            $p += 46 + $e['nameLen'] + $e['extraLen'] + $e['commentLen'];
        }
    }

    public function has(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    public function names(): array
    {
        return array_keys($this->entries);
    }

    /** Uncompressed size of an entry, or null if missing. */
    public function size(string $name): ?int
    {
        return isset($this->entries[$name]) ? (int)$this->entries[$name]['usize'] : null;
    }

    /** Contents of an entry, or null if missing, unsupported or too large. */
    public function read(string $name, int $maxBytes = 200 * 1024 * 1024): ?string
    {
        $e = $this->entries[$name] ?? null;
        if (!$e || $e['usize'] > $maxBytes || $e['csize'] > $maxBytes) {
            return null;
        }
        fseek($this->fh, $e['offset']);
        $h = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen', fread($this->fh, 30));
        if ($h['sig'] !== 0x04034b50) {
            return null;
        }
        fseek($this->fh, $e['offset'] + 30 + $h['nameLen'] + $h['extraLen']);
        $data = '';
        while (strlen($data) < $e['csize'] && !feof($this->fh)) {
            $data .= fread($this->fh, min(8 * 1024 * 1024, $e['csize'] - strlen($data)));
        }
        if ($e['method'] === 0) {
            return $data;
        }
        if ($e['method'] === 8) {
            $out = @gzinflate($data);
            return $out === false ? null : $out;
        }
        return null;
    }
}

/**
 * Minimal zip writer: entries are written one after another straight into the file (photos are stored as they are,
 * other files deflated). No zip64, so the archive must stay below 4 GB and 65535 entries.
 */
final class ZipWriter
{
    /** @var resource */
    private $fh;
    private string $central = '';
    private int $count = 0;
    private int $time;
    private int $date;

    public function __construct(string $path)
    {
        $fh = fopen($path, 'wb');
        if (!$fh) {
            throw new RuntimeException('Could not create ' . basename($path) . '.');
        }
        $this->fh = $fh;
        $now = getdate();
        $this->time = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
        $this->date = (($now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
    }

    /** Add a file from disk; already compressed formats (images) are stored, everything else deflated. */
    public function addFile(string $path, string $name): void
    {
        if (preg_match('/\.(jpe?g|png|gif|webp|zip|gz)$/i', $name)) {
            $size = (int)filesize($path);
            $crc = (int)hexdec(hash_file('crc32b', $path));
            $this->header($name, 0, $crc, $size, $size);
            $in = fopen($path, 'rb');
            if (!$in || stream_copy_to_stream($in, $this->fh) !== $size) {
                throw new RuntimeException("Could not read $name.");
            }
            fclose($in);
            return;
        }
        $data = file_get_contents($path);
        if ($data === false) {
            throw new RuntimeException("Could not read $name.");
        }
        $this->addString($name, $data);
    }

    public function addString(string $name, string $data): void
    {
        $packed = gzdeflate($data, 6);
        $this->header($name, 8, (int)hexdec(hash('crc32b', $data)), strlen($packed), strlen($data));
        fwrite($this->fh, $packed);
    }

    /** Write the central directory and close the file. */
    public function close(): void
    {
        $offset = ftell($this->fh);
        fwrite($this->fh, $this->central);
        fwrite($this->fh, pack('VvvvvVVv', 0x06054b50, 0, 0, $this->count, $this->count, strlen($this->central), $offset, 0));
        fclose($this->fh);
    }

    private function header(string $name, int $method, int $crc, int $csize, int $usize): void
    {
        $offset = ftell($this->fh);
        if ($offset + $csize + 30 + strlen($name) > 0xFFFFFFFF || $usize > 0xFFFFFFFF || $this->count >= 0xFFFF) {
            throw new RuntimeException('The backup is too large (more than 4 GB or 65535 files).');
        }
        $flags = 0x0800; // file names are UTF-8
        fwrite($this->fh, pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, $this->time, $this->date, $crc, $csize, $usize, strlen($name), 0) . $name);
        $this->central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $flags, $method, $this->time, $this->date, $crc, $csize, $usize,
                strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $this->count++;
    }
}
