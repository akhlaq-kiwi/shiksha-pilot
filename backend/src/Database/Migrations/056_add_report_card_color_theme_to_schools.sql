-- Migration 056: Ensure report_card_color_theme exists on schools table
ALTER TABLE schools
    ADD COLUMN IF NOT EXISTS report_card_color_theme VARCHAR(50) NULL DEFAULT 'classic' AFTER report_card_remark;
