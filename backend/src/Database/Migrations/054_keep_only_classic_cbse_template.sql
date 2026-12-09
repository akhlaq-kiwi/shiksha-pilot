-- Migration 054: Retain only Classic CBSE Style report card template in Super Admin
-- Reassign any schools or academic years referencing deprecated templates (modern, traditional, primary_compact)
-- to Classic CBSE Style (id = 2), then remove the deprecated template rows.

INSERT INTO `report_card_templates` (`id`, `name`, `code`, `description`, `layout_config`, `is_system_default`) VALUES
(2, 'Classic CBSE Style', 'cbse_classic', 'Formal CBSE style layout with double border, term-wise breakdown, grade points, and 2-signature layout.', '{"header_style":"cbse","color_theme":"classic","show_ranks":true,"show_gpa":true,"show_attendance":true,"show_promotion_status":true,"signatures":["Class Teacher","Principal"]}', 1)
ON DUPLICATE KEY UPDATE
  `is_system_default` = 1;

UPDATE `schools` s
JOIN `report_card_templates` rct ON s.`report_card_template_id` = rct.`id`
SET s.`report_card_template_id` = 2
WHERE rct.`code` IN ('modern', 'traditional', 'primary_compact');

UPDATE `academic_years` ay
JOIN `report_card_templates` rct ON ay.`report_card_template_id` = rct.`id`
SET ay.`report_card_template_id` = 2
WHERE rct.`code` IN ('modern', 'traditional', 'primary_compact');

DELETE FROM `report_card_templates`
WHERE `code` IN ('modern', 'traditional', 'primary_compact');
