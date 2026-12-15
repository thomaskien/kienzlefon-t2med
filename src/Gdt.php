<?php
declare(strict_types=1);
namespace Kienzlefon;

final class Gdt
{
    public function __construct(private array $config, private array $clients) {}
    public static function record(int $number, string $sender = 'AUFRUF', string $receiver = 'T2MED_PX'): string
    {
        if ($number < 1 || $number > 999999999999) throw new \InvalidArgumentException('Ungültige Patientennummer.');
        foreach ([$sender,$receiver] as $v) if (!preg_match('/^[A-Za-z0-9_-]{1,8}$/D', $v)) throw new \InvalidArgumentException('Ungültige GDT-Kennung.');
        $fields = [['8000','6301'],['8100','00000'],['8315',$receiver],['8316',$sender],['9206','2'],['9218','02.10'],['3000',(string)$number]];
        // All payload values are ASCII, which is byte-identical in CP437.
        $encode = static function (array $rows): string {
            $out = '';
            foreach ($rows as [$key,$value]) $out .= sprintf('%03d', strlen($value) + 9) . $key . $value . "\r\n";
            return $out;
        };
        $fields[1][1] = sprintf('%05d', strlen($encode($fields)));
        return $encode($fields);
    }
    public function write(string $clientId, int $number): array
    {
        $client = $this->clients[$clientId] ?? throw new \InvalidArgumentException('Unbekannter Arbeitsplatz.');
        $root = realpath($this->config['root']);
        $folder = $this->config['root'] . '/' . $client['directory'];
        if (!$root || is_link($folder) || realpath($folder) !== $root . '/' . $client['directory'] || !is_dir($folder)) throw new \RuntimeException('GDT-Verzeichnis des Arbeitsplatzes fehlt oder ist ungültig.');
        return $this->publish($folder, self::record($number, $this->config['sender'], $this->config['receiver']), false);
    }

    /** The root is provisioned by the installer. Only a single, literal extension may be created here. */
    public function writeExtension(string $extension, int $number): array
    {
        if (!preg_match('/^[0-9]{1,12}$/D',$extension)) throw new ControlError('invalid_request');
        $payload = self::record($number,$this->config['sender'],$this->config['receiver']);
        $path = rtrim($this->config['root'],'/');
        clearstatcache(true);
        $root = realpath($path);
        if (!$root || $root === '/' || !is_dir($root) || is_link($path)
            || !preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]*$/D',$this->config['filename'])) {
            throw new ControlError('gdt_unavailable');
        }
        $folder = $root.'/'.$extension;
        if (@lstat($folder) === false) {
            // A second process can create the same directory. Check what exists after mkdir in either case.
            $mask = umask(0007);
            try { @mkdir($folder,0770,false); }
            finally { umask($mask); }
        }
        clearstatcache(true);
        if (is_link($folder) || realpath($folder) !== $folder || !is_dir($folder)) throw new ControlError('gdt_unavailable');
        try {
            return $this->publish($folder,$payload,true);
        } catch (\RuntimeException) {
            throw new ControlError('gdt_unavailable');
        }
    }

    private function publish(string $folder, string $payload, bool $strict): array
    {
        $target = $folder.'/'.$this->config['filename'];
        $directory = @lstat($folder);
        if (!$directory || ($directory['mode'] & 0170000) !== 0040000 || ($strict && !self::safeTarget($target))) {
            throw new \RuntimeException('Ungültiges GDT-Ziel.');
        }
        // Exclusive creation in the destination directory keeps the write on one filesystem.
        $temp = $folder.'/.kienzlefon-'.bin2hex(random_bytes(16));
        $mask = umask(0007);
        try { $file = @fopen($temp,'xb'); }
        finally { umask($mask); }
        if (!$file) throw new \RuntimeException('GDT-Verzeichnis nicht beschreibbar.');
        $published = false;
        $stat = fstat($file);
        try {
            if (!$stat || !self::sameFile($folder,$directory) || !self::sameFile($temp,$stat)
                || ($stat['mode'] & 0777) !== 0660 || $stat['nlink'] !== 1) {
                throw new \RuntimeException('Unsichere temporäre GDT-Datei.');
            }
            if (@fwrite($file,$payload) !== strlen($payload) || !@fflush($file) || !@fsync($file)) {
                throw new \RuntimeException('GDT-Datei konnte nicht vollständig geschrieben werden.');
            }
            if (!self::sameFile($folder,$directory) || !self::sameFile($temp,$stat)
                || ($strict && !self::safeTarget($target)) || !@rename($temp,$target)) {
                throw new \RuntimeException('GDT-Datei konnte nicht veröffentlicht werden.');
            }
            $published = true;
        } finally {
            fclose($file);
            if (!$published && $stat && self::sameFile($folder,$directory) && self::sameFile($temp,$stat)) @unlink($temp);
        }
        return ['status'=>'sent', 'message'=>'Aufruf an T2med übergeben.'];
    }

    private static function sameFile(string $path, array $original): bool
    {
        clearstatcache(true);
        $current = @lstat($path);
        return $current && $current['dev'] === $original['dev'] && $current['ino'] === $original['ino'];
    }

    private static function safeTarget(string $target): bool
    {
        clearstatcache(true);
        $stat = @lstat($target);
        return !$stat || (($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1);
    }
}
