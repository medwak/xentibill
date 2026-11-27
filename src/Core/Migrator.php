<?php

declare(strict_types=1);

namespace Xentibill\Core;

final class Migrator
{
    public function __construct(private Db $db, private string $dir)
    {
    }

    /** @return list<string> names of migrations applied in this run */
    public function migrate(): array
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
        $done = array_column($this->db->all('SELECT name FROM schema_migrations'), 'name');
        $files = glob($this->dir . '/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            $sql = (string) file_get_contents($file);
            $this->db->transaction(function (Db $db) use ($sql, $name) {
                $db->pdo()->exec($sql);
                $db->exec('INSERT INTO schema_migrations (name) VALUES (:n)', ['n' => $name]);
            });
            $applied[] = $name;
        }
        return $applied;
    }
}
