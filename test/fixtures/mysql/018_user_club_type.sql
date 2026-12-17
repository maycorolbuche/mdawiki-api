ALTER TABLE `users`
    MODIFY COLUMN `club_type` ENUM('pathfinders', 'adventurers')
    COLLATE utf8mb4_bin DEFAULT NULL;
