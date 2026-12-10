<?php
declare(strict_types=1);

/**
 * IP -> country, offline. Built monthly from the free DB-IP "IP to Country Lite" CSV (CC BY 4.0, https://db-ip.com),
 * so visitor IPs are never sent to a third-party service.
 * Files: storage/geo/v4.bin (4-byte start + 2-letter code per record), v6.bin (16 + 2), sorted by start.
 */
final class Geo
{
    private const URL = 'https://download.db-ip.com/free/dbip-country-lite-%s.csv.gz';
    public const MAX_AGE = 32 * 86400;

    public function __construct(private string $dir)
    {
    }

    public function country(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        $len = strlen($bin);
        $file = $this->dir . ($len === 4 ? '/v4.bin' : '/v6.bin');
        if (!is_file($file)) {
            return '';
        }
        $rec = $len + 2;
        $n = intdiv((int) filesize($file), $rec);
        $fh = fopen($file, 'rb');
        if (!$fh || !$n) {
            return '';
        }
        // Last record whose start <= ip.
        $lo = 0;
        $hi = $n - 1;
        $found = -1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            fseek($fh, $mid * $rec);
            $start = (string) fread($fh, $len);
            if (strcmp($start, $bin) <= 0) {
                $found = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        $cc = '';
        if ($found >= 0) {
            fseek($fh, $found * $rec + $len);
            $cc = (string) fread($fh, 2);
        }
        fclose($fh);
        return preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'ZZ' ? $cc : '';
    }

    public function isStale(): bool
    {
        $f = $this->dir . '/v4.bin';
        return !is_file($f) || time() - filemtime($f) > self::MAX_AGE;
    }

    /** Builds v4.bin and v6.bin from a DB-IP CSV(.gz): "start,end,CC" per line. @return int records */
    public function build(string $csvGz): int
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
        $in = gzopen($csvGz, 'rb');
        if (!$in) {
            throw new RuntimeException('cannot open geo csv');
        }
        $out = [4 => fopen($this->dir . '/v4.bin.tmp', 'wb'), 16 => fopen($this->dir . '/v6.bin.tmp', 'wb')];
        $buf = [4 => '', 16 => ''];
        $count = 0;
        while (($line = gzgets($in)) !== false) {
            $p = explode(',', trim($line));
            if (count($p) < 3) {
                continue;
            }
            $start = @inet_pton(trim($p[0], '"'));
            $cc = strtoupper(trim($p[2], "\" \r\n"));
            if ($start === false || !isset($out[strlen($start)]) || strlen($cc) !== 2) {
                continue;
            }
            $buf[strlen($start)] .= $start . $cc;
            $count++;
            foreach ($buf as $k => $b) {
                if (strlen($b) > 65536) {
                    fwrite($out[$k], $b);
                    $buf[$k] = '';
                }
            }
        }
        gzclose($in);
        foreach ($out as $k => $fh) {
            fwrite($fh, $buf[$k]);
            fclose($fh);
        }
        if ($count < 1000) {
            throw new RuntimeException("geo csv has only $count rows");
        }
        rename($this->dir . '/v4.bin.tmp', $this->dir . '/v4.bin');
        rename($this->dir . '/v6.bin.tmp', $this->dir . '/v6.bin');
        return $count;
    }

    /** Download this month's file (or last month's, early in the month) and rebuild. */
    public function update(string $userAgent): int
    {
        $tmp = $this->dir . '/dbip.csv.gz';
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
        $err = '';
        foreach ([date('Y-m'), date('Y-m', strtotime('first day of last month'))] as $month) {
            $fh = fopen($tmp, 'wb');
            $ch = curl_init(sprintf(self::URL, $month));
            curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 180,
                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_USERAGENT => $userAgent, CURLOPT_FAILONERROR => true]);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fh);
            if ($ok && filesize($tmp) > 100000) {
                try {
                    return $this->build($tmp);
                } finally {
                    @unlink($tmp);
                }
            }
        }
        @unlink($tmp);
        throw new RuntimeException('geo download failed: ' . $err);
    }
}
