CREATE TABLE `reference_cache` (
    `id` VARCHAR(32) NOT NULL,
    `group_key` VARCHAR(32) NOT NULL,
    `created` DATETIME NOT NULL,
    `job_id` INT DEFAULT NULL,
    `args` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
    `data` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
    INDEX `idx_group` (`group_key`),
    INDEX `idx_created` (`created`),
    PRIMARY KEY(`id`)
) DEFAULT CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci` ENGINE = `InnoDB`;
