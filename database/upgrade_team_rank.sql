-- ═══════════════════════════════════════════════════════════
-- InsureCloud 업그레이드: 직급(rank) + 팀 공용 자료실(is_team)
-- 기존 운영 DB에 1회 실행 (phpMyAdmin 등에서 실행)
-- 이미 적용된 경우 컬럼 중복 오류가 나면 해당 줄만 건너뛰면 됩니다.
-- ═══════════════════════════════════════════════════════════

ALTER TABLE `users`
  ADD COLUMN `rank` ENUM('FC','팀장','지사장','본부장','관리자') NOT NULL DEFAULT 'FC' AFTER `role`;

ALTER TABLE `folders`
  ADD COLUMN `is_team` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_customer_folder`,
  ADD KEY `idx_team` (`is_team`,`parent_id`);

ALTER TABLE `files`
  ADD COLUMN `is_team` TINYINT(1) NOT NULL DEFAULT 0 AFTER `file_type`,
  ADD KEY `idx_file_team` (`is_team`,`folder_id`);

-- 기존 admin 계정은 관리자 직급으로
UPDATE `users` SET `rank`='관리자' WHERE `role`='admin';
