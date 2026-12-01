-- =====================================================================
-- Migration 002: System reference data
--
-- Built-in report card template. schools.report_card_template_id points
-- at this id and the report card engine resolves layouts by its code.
-- =====================================================================

INSERT IGNORE INTO `report_card_templates` (`id`, `name`, `code`, `description`, `layout_config`, `is_system_default`) VALUES (2,'Classic CBSE Style','cbse_classic','Formal CBSE style layout with double border, term-wise breakdown, grade points, and 2-signature layout.','{\"header_style\":\"cbse\",\"color_theme\":\"classic\",\"show_ranks\":true,\"show_gpa\":true,\"show_attendance\":true,\"show_promotion_status\":true,\"signatures\":[\"Class Teacher\",\"Principal\"]}',1);
