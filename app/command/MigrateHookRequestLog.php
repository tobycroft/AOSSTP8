<?php

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

class MigrateHookRequestLog extends Command
{
    protected function configure(): void
    {
        $this->setName('hook:migrate-request-log')
            ->setDescription('Create the Hook request log table and move legacy request records');
    }

    protected function execute(Input $input, Output $output): int
    {
        Db::execute("CREATE TABLE IF NOT EXISTS `ao_hook_request_log` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `source_id` BIGINT UNSIGNED NULL,
            `tag` VARCHAR(255) NOT NULL DEFAULT '',
            `ip` VARCHAR(45) NOT NULL DEFAULT '',
            `method` VARCHAR(10) NOT NULL DEFAULT '',
            `path` VARCHAR(255) NOT NULL DEFAULT '',
            `success` TINYINT(1) NOT NULL DEFAULT 0,
            `reason` VARCHAR(500) NOT NULL DEFAULT '',
            `date` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_source_id` (`source_id`),
            KEY `idx_date` (`date`),
            KEY `idx_tag` (`tag`),
            KEY `idx_success` (`success`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $migrated = $this->migrateLegacyRows();
        $output->writeln('Hook request log migration completed: ' . $migrated . ' records.');
        return 0;
    }

    protected function migrateLegacyRows(): int
    {
        return Db::transaction(function (): int {
            $migrated = 0;
            do {
                $rows = Db::name('ao_hook_log')
                    ->where('url', 'like', 'request://%')
                    ->order('id', 'asc')
                    ->limit(1000)
                    ->select()
                    ->toArray();
                foreach ($rows as $row) {
                    $remark = (string)($row['remark'] ?? '');
                    $method = '-';
                    if (preg_match('/^\[请求\]\s+([A-Z]+)\s+/', $remark, $match) === 1) {
                        $method = $match[1];
                    }
                    $path = (string)($row['url'] ?? '');
                    if (str_starts_with($path, 'request://')) {
                        $path = substr($path, strlen('request://'));
                    }
                    $data = [
                        'source_id' => (int)$row['id'],
                        'tag' => mb_substr((string)($row['tag'] ?? ''), 0, 255),
                        'ip' => mb_substr((string)($row['ip'] ?? ''), 0, 45),
                        'method' => mb_substr($method, 0, 10),
                        'path' => mb_substr($path, 0, 255),
                        'success' => (int)($row['success'] ?? 0),
                        'reason' => mb_substr((string)($row['recv'] ?? ''), 0, 500),
                        'date' => $row['date'],
                    ];
                    if (!Db::name('ao_hook_request_log')->where('source_id', $data['source_id'])->value('id')) {
                        Db::name('ao_hook_request_log')->insert($data);
                    }
                    $migrated++;
                }
                Db::name('ao_hook_log')->whereIn('id', array_column($rows, 'id'))->delete();
            } while (count($rows) === 1000);

            return $migrated;
        });
    }
}
