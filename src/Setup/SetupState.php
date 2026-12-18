<?php
declare(strict_types=1);

namespace BlogSite\Setup;

/** Serverseitiger Setup-Fortschritt außerhalb des Webroots; atomar geschrieben, ohne Geheimnisse. */
final class SetupState
{
    public function __construct(private readonly string $file)
    {
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        $d = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null;
        return is_array($d) ? $d : ['steps' => [], 'checklist' => []];
    }

    /** @param callable(array<string,mixed>):array<string,mixed> $mutate */
    public function update(callable $mutate): array
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $fh = fopen($this->file . '.lock', 'c');
        flock($fh, LOCK_EX);
        $new = $mutate($this->all());
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        @chmod($tmp, 0600);
        rename($tmp, $this->file);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $new;
    }

    public function done(string $step, string $status = 'done'): void
    {
        $this->update(static function (array $s) use ($step, $status) {
            $s['steps'][$step] = ['status' => $status, 'at' => time()];
            return $s;
        });
    }

    public function status(string $step): string
    {
        return (string) ($this->all()['steps'][$step]['status'] ?? 'todo');
    }

    public function clear(): void
    {
        foreach ([$this->file, $this->file . '.lock'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
    }
}
