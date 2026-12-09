<?php
declare(strict_types=1);

final class Store
{
    public function __construct(private string $dir)
    {
    }

    private function path(string $name = 'rates'): string
    {
        return $this->dir . '/' . $name . '.json';
    }

    public function load(string $name = 'rates'): ?array
    {
        $file = $this->path($name);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    public function save(array $data, string $name = 'rates'): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new RuntimeException("Cannot create {$this->dir}");
        }
        $tmp = $this->path($name) . '.' . getmypid() . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $this->path($name))) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write $name.json");
        }
    }
}
