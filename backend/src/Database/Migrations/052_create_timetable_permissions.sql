-- Migration 052: Timetable teacher management permissions

CREATE TABLE IF NOT EXISTS timetable_permissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    school_id INT NOT NULL,
    teacher_staff_id INT NOT NULL,
    user_id INT NULL DEFAULT NULL,
    can_manage TINYINT(1) NOT NULL DEFAULT 1,
    granted_by_user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_ttp_school_staff (school_id, teacher_staff_id),
    KEY idx_ttp_school_manage (school_id, can_manage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
