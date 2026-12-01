-- Migration 025: Ensure built-in Classic CBSE Style report card template exists and is marked system default
INSERT INTO `report_card_templates` (`id`, `name`, `code`, `description`, `layout_config`, `is_system_default`) VALUES
(2, 'Classic CBSE Style', 'cbse_classic', 'Formal CBSE style layout with double border, term-wise breakdown, grade points, and 2-signature layout.', '{"header_style":"cbse","color_theme":"classic","show_ranks":true,"show_gpa":true,"show_attendance":true,"show_promotion_status":true,"signatures":["Class Teacher","Principal"]}', 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `description` = VALUES(`description`),
  `layout_config` = VALUES(`layout_config`),
  `is_system_default` = 1;
