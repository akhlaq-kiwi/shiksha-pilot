import React from 'react';
import { compileReportCardData } from '../../common/services/reportCardEngine';
import ClassicCBSEReportCardTemplate from './templates/ClassicCBSEReportCardTemplate';
import SinglePageReportCardWrapper from './SinglePageReportCardWrapper';

/**
 * Report Card Renderer (Layer 2 Presentation Dispatcher)
 * Receives normalized card data & template selection, rendering the Classic CBSE presentation component.
 */
export default function ReportCardRenderer({
  card = {},
  schoolProfile = {},
  currentYear = {},
  exam = {},
  forcedTemplateCode = null,
  customConfig = null,
  gradeScales = []
}) {
  const activeScales = Array.isArray(gradeScales) && gradeScales.length > 0
    ? gradeScales
    : (schoolProfile?.grade_scales || card?.grade_scales || []);

  // Step 1: Layer 1 calculation & data standardization
  const reportData = compileReportCardData(card, schoolProfile, currentYear, exam, activeScales);

  const activeTemplateCode = forcedTemplateCode || schoolProfile?.report_card_template?.code || card?.school?.report_card_template?.code || 'cbse_classic';
  
  // Resolve theme preference from customConfig, schoolProfile, layoutConfig or localStorage
  const schoolId = schoolProfile?.id || card?.school?.id || card?.school_id || '';
  const localTheme = typeof window !== 'undefined' && schoolId ? localStorage.getItem(`report_card_theme_${schoolId}`) : null;
  const activeColorTheme = customConfig?.color_theme 
    || schoolProfile?.report_card_color_theme 
    || schoolProfile?.report_card_template?.layout_config?.color_theme 
    || localTheme 
    || null;

  const baseConfig = customConfig || schoolProfile?.report_card_template?.layout_config || card?.school?.report_card_template?.layout_config || {};
  const layoutConfig = {
    ...baseConfig,
    ...(activeColorTheme ? { color_theme: activeColorTheme } : {})
  };

  return (
    <SinglePageReportCardWrapper subjectsCount={reportData.subjects?.length || 0}>
      <ClassicCBSEReportCardTemplate
        data={reportData}
        config={layoutConfig}
        colorTheme={activeColorTheme}
        templateCode={activeTemplateCode}
      />
    </SinglePageReportCardWrapper>
  );
}
