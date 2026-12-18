-- V3 附件地址策略（与 AossTGW/migrations/011_attachment_url_policy.sql 同构）
--
-- 两套服务（AOSS / TGW）共用 aoss 库：TGW 迁移可能已经执行过，因此这里的
-- DDL 必须幂等。MySQL 不支持 ADD COLUMN IF NOT EXISTS，用 information_schema
-- 判断列是否存在后再拼 ALTER。
--
-- 1) ao_v3_project.attachment_permanent：0=该项目只能拿到 /file/ 临时地址；
-- 2) system_param.attach_max_ttl：file 临时地址允许的最长有效期（秒），
--    后台「系统参数」页直接编辑，未配置时回退 config/attach.php 与 env。

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'ao_v3_project'
    AND COLUMN_NAME = 'attachment_permanent'
);
SET @ddl = IF(@col_exists = 0,
  'ALTER TABLE `ao_v3_project` ADD COLUMN `attachment_permanent` TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''是否允许获取永久 attachment 地址：1=允许（默认），0=仅允许 file 临时地址'' AFTER `rate_limit`',
  'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO `system_param` (`key`, `value`)
SELECT 'attach_max_ttl', '604800'
WHERE NOT EXISTS (SELECT 1 FROM `system_param` WHERE `key` = 'attach_max_ttl');
