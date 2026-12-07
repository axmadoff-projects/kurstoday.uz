<?php
declare(strict_types=1);

final class Store
{
    public function __construct(private string $dir)
    {
    }

    private function path(): string
    {
        return $this->dir . '/rates.json';
    }

    public function load(): ?array
    {
        $file = $this->path();
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    public function save(array $data): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new RuntimeException("Cannot create {$this->dir}");
        }
        $tmp = $this->path() . '.' . getmypid() . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $this->path())) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write rates.json');
        }
    }
}
