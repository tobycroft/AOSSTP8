<?php

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

class MigrateHookTlsVerify extends Command
{
    protected function configure(): void
    {
        $this->setName('hook:migrate-tls-verify')
            ->setDescription('Add the per-Hook TLS verification setting');
    }

    protected function execute(Input $input, Output $output): int
    {
        $columns = Db::query("SHOW COLUMNS FROM `ao_hook` LIKE 'tls_verify'");
        if (empty($columns)) {
            Db::execute("ALTER TABLE `ao_hook` ADD COLUMN `tls_verify` TINYINT(1) NOT NULL DEFAULT 1 AFTER `full_url`");
            $output->writeln('Added ao_hook.tls_verify.');
        } else {
            $output->writeln('ao_hook.tls_verify already exists.');
        }

        return 0;
    }
}
