-- Migration 057: Ensure schools and academic_years point to valid Classic CBSE template (id = 2)
-- when color theme variants are selected, and remove accidental empty Quarterly/Half Yearly/Annual rows.

UPDATE schools s
LEFT JOIN report_card_templates rct ON s.report_card_template_id = rct.id
SET s.report_card_template_id = 2
WHERE s.report_card_template_id IS NULL OR rct.id IS NULL;

UPDATE academic_years ay
LEFT JOIN report_card_templates rct ON ay.report_card_template_id = rct.id
SET ay.report_card_template_id = 2
WHERE ay.report_card_template_id IS NULL OR rct.id IS NULL;

DELETE e FROM examinations e
LEFT JOIN examination_papers ep ON ep.exam_id = e.id
WHERE e.parent_id IS NULL
  AND e.name IN ('Quarterly Examination', 'Half Yearly Examination', 'Annual Examination')
  AND (e.template_code = '' OR e.template_code = 'modern' OR e.template_code IS NULL)
  AND ep.id IS NULL
  -- Never delete a parent that still has sub-tests: fk_examinations_parent is
  -- ON DELETE CASCADE, so it would silently wipe the children and their marks.
  AND NOT EXISTS (
      SELECT 1 FROM (
          SELECT DISTINCT parent_id
          FROM examinations
          WHERE parent_id IS NOT NULL
      ) ch
      WHERE ch.parent_id = e.id
  )
  AND EXISTS (
      SELECT 1 FROM (
          SELECT school_id, academic_year_id
          FROM examinations
          WHERE template_code = 'cbse_classic'
      ) cbse
      WHERE cbse.school_id = e.school_id
        AND cbse.academic_year_id = e.academic_year_id
  );
