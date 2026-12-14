CREATE TABLE IF NOT EXISTS `v2_user_device` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `user_id` int(11) NOT NULL,
    `slot` int(11) DEFAULT NULL,
    `name` varchar(96) CHARACTER SET utf8mb4 DEFAULT NULL,
    `hwid_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `uuid` char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `created_at` int(11) NOT NULL,
    `updated_at` int(11) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `user_hwid` (`user_id`, `hwid_hash`),
    UNIQUE KEY `user_slot` (`user_id`, `slot`),
    UNIQUE KEY `device_uuid` (`uuid`),
    CONSTRAINT `device_account` FOREIGN KEY (`user_id`) REFERENCES `v2_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1000000000 DEFAULT CHARSET=utf8;
