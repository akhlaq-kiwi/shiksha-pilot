-- Academic-year-scoped handwritten signatures for Teachers and Principals.
-- Ensures signature upload, replacement, removal, or staff deactivation in one
-- academic year never alters or breaks report cards of other academic years.

CREATE TABLE IF NOT EXISTS `user_signatures` (
  `id` int NOT NULL AUTO_INCREMENT,
  `school_id` int NOT NULL,
  `academic_year_id` int NOT NULL,
  `user_id` int DEFAULT NULL,
  `staff_id` int DEFAULT NULL,
  `role_scope` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'TEACHER',
  `signature_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_sig_school_ay_role` (`school_id`, `academic_year_id`, `role_scope`),
  KEY `idx_user_sig_user_ay` (`user_id`, `academic_year_id`),
  KEY `idx_user_sig_staff_ay` (`staff_id`, `academic_year_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
