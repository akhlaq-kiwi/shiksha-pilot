/**
 * Report Card Color Themes Configuration
 * 6 Premium, very light, soft pastel color themes for CBSE Classic Report Cards.
 * Template 1 is Classic CBSE Slate (Default, unchanged), plus 5 elegant, soft pastel color variants.
 */

export const REPORT_CARD_THEMES = {
  classic: {
    key: 'classic',
    templateCode: 'cbse_classic',
    templateId: 2,
    name: 'Classic Slate (Default)',
    displayName: 'Classic CBSE Slate',
    subtitle: 'Warm amber & cream CBSE format with honey amber accents, cream sheet, and crisp tabular highlights.',
    tag: 'Formal Monochrome',
    badgeClass: 'bg-amber-50 text-[#CB6804] border-[#FDE68A]',
    swatches: {
      primary: '#CB6804', // Honey Amber CTA / Banner
      secondary: '#FAF8F5', // Warm Linen / Cream sheet
      accent: '#F5EFE6', // Subtle warm beige header
      lightBg: '#FAF8F5', // Warm Linen / Cream
      border: '#D97706', // Outer certificate amber border
      borderLeft: '#CB6804', // Left accent bar
      labelColor: '#CB6804',
      textColor: '#FFFFFF',
      canvasColor: '#FAF8F5',
    },
    styles: {
      cardBg: '#FAF8F5',
      outerBorder: '6px double #D97706',
      headerBorder: 'border-b-2 border-[#D97706]',
      schoolLogoBorder: 'border-2 border-[#D97706] bg-[#0F172A] text-white',
      schoolNameText: 'text-[#0F172A]',
      schoolAddressText: 'text-[#475569]',
      examBanner: 'bg-[#CB6804] text-white border border-[#B45309] rounded-md',
      studentTableBorder: 'border border-[#CBD5E1] bg-white',
      studentCellBorder: 'border-[#CBD5E1]',
      studentLabelBg: 'bg-[#F5EFE6] text-[#475569]',
      studentValueText: 'text-[#0F172A]',
      marksTableBorder: 'border border-[#CBD5E1] bg-white',
      marksHeaderBg1: 'bg-[#F5EFE6] text-[#475569] border-b border-[#CBD5E1]',
      marksHeaderBg2: 'bg-[#FAF8F5] text-[#475569] border-b border-[#CBD5E1]',
      marksHeaderDivider: 'border-r border-[#CBD5E1]',
      marksSubHeaderDivider: 'border-r border-[#CBD5E1]',
      marksCellBorder: 'border-[#CBD5E1]',
      marksCellText: 'text-[#0F172A]',
      marksRowEvenBg: 'bg-white',
      marksRowOddBg: 'bg-[#FAF8F5]',
      marksGradeAccentText: 'text-[#CB6804]',
      marksTotalRowBg: 'bg-[#FFFBEB] text-[#0F172A]',
      marksTotalRowBorder: 'border-t-2 border-[#D97706]',
      statCardTotal: 'bg-white border border-[#CBD5E1] text-[#475569]',
      statCardPercentage: 'bg-white border border-[#CBD5E1] text-[#475569]',
      statCardGrade: 'bg-white border border-[#CBD5E1] text-[#475569]',
      statCardAttendance: 'bg-white border border-[#CBD5E1] text-[#475569]',
      statCardRank: 'bg-white border border-[#CBD5E1] text-[#475569]',
      statCardValueText: 'text-[#0F172A]',
      statCardGradeValueText: 'text-[#CB6804]',
      remarksBox: 'mt-2.5 bg-white border border-[#E2E8F0] border-l-4 border-l-[#CB6804] px-3.5 py-2 rounded-lg',
      remarksLabel: 'text-[#0F172A]',
      remarksText: 'text-[#475569]',
      signatureBorder: 'border-[#0F172A]',
      signatureText: 'text-[#475569]'
    }
  },

  royal_blue: {
    key: 'royal_blue',
    templateCode: 'cbse_royal_blue',
    templateId: 5,
    name: 'Soft Sky Sapphire',
    displayName: 'Soft Sky Sapphire',
    subtitle: 'Light pastel sky blue double border with gentle ice-blue tables and crystal accents.',
    tag: 'Sky & Azure Pastel',
    badgeClass: 'bg-sky-50 text-sky-800 border-sky-200',
    swatches: {
      primary: '#38bdf8', // Sky 400 (very soft light pastel blue)
      secondary: '#7dd3fc', // Sky 300
      accent: '#bae6fd', // Sky 200
      lightBg: '#f0f9ff', // Sky 50
      border: '#bae6fd', // Sky 200
    },
    styles: {
      outerBorder: '6px double #38bdf8',
      headerBorder: 'border-b-2 border-sky-300',
      schoolLogoBorder: 'border-2 border-sky-400 text-sky-800',
      schoolNameText: 'text-sky-950',
      schoolAddressText: 'text-slate-500',
      examBanner: 'border-y border-sky-200 text-sky-900 bg-sky-50/50',
      studentTableBorder: 'border border-sky-200',
      studentCellBorder: 'border-sky-100',
      studentLabelBg: 'bg-sky-50/80',
      studentValueText: 'text-slate-800',
      marksTableBorder: 'border border-sky-300',
      marksHeaderBg1: 'bg-sky-100 text-sky-950 font-bold',
      marksHeaderBg2: 'bg-sky-50 text-sky-900 font-bold',
      marksHeaderDivider: 'border-r border-sky-200',
      marksSubHeaderDivider: 'border-r border-sky-200',
      marksCellBorder: 'border-sky-100',
      marksCellText: 'text-slate-800',
      marksTotalRowBg: 'bg-sky-50/80',
      marksTotalRowBorder: 'border-t-2 border-sky-300',
      statCardTotal: 'bg-sky-50/90 border border-sky-200 text-sky-900 text-sky-950',
      statCardPercentage: 'bg-blue-50/90 border border-blue-200 text-blue-900 text-blue-950',
      statCardGrade: 'bg-sky-50/90 border border-sky-200 text-sky-900 text-sky-950',
      statCardAttendance: 'bg-blue-50/90 border border-blue-200 text-blue-900 text-blue-950',
      statCardRank: 'bg-sky-50/90 border border-sky-200 text-sky-900 text-sky-950',
      remarksLabel: 'text-sky-950',
      remarksText: 'text-sky-700',
      signatureBorder: 'border-sky-300',
      signatureText: 'text-sky-900'
    }
  },

  emerald_green: {
    key: 'emerald_green',
    templateCode: 'cbse_emerald_green',
    templateId: 6,
    name: 'Soft Sage Mint',
    displayName: 'Soft Sage Mint',
    subtitle: 'Light botanical pastel mint double border with delicate sage headers and fresh highlights.',
    tag: 'Sage & Mint Pastel',
    badgeClass: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    swatches: {
      primary: '#34d399', // Emerald 400 (very soft light mint)
      secondary: '#6ee7b7', // Emerald 300
      accent: '#a7f3d0', // Emerald 200
      lightBg: '#ecfdf5', // Emerald 50
      border: '#a7f3d0', // Emerald 200
    },
    styles: {
      outerBorder: '6px double #34d399',
      headerBorder: 'border-b-2 border-emerald-300',
      schoolLogoBorder: 'border-2 border-emerald-400 text-emerald-800',
      schoolNameText: 'text-emerald-950',
      schoolAddressText: 'text-slate-500',
      examBanner: 'border-y border-emerald-200 text-emerald-900 bg-emerald-50/50',
      studentTableBorder: 'border border-emerald-200',
      studentCellBorder: 'border-emerald-100',
      studentLabelBg: 'bg-emerald-50/80',
      studentValueText: 'text-slate-800',
      marksTableBorder: 'border border-emerald-300',
      marksHeaderBg1: 'bg-emerald-100 text-emerald-950 font-bold',
      marksHeaderBg2: 'bg-emerald-50 text-emerald-900 font-bold',
      marksHeaderDivider: 'border-r border-emerald-200',
      marksSubHeaderDivider: 'border-r border-emerald-200',
      marksCellBorder: 'border-emerald-100',
      marksCellText: 'text-slate-800',
      marksTotalRowBg: 'bg-emerald-50/80',
      marksTotalRowBorder: 'border-t-2 border-emerald-300',
      statCardTotal: 'bg-emerald-50/90 border border-emerald-200 text-emerald-900 text-emerald-950',
      statCardPercentage: 'bg-teal-50/90 border border-teal-200 text-teal-900 text-teal-950',
      statCardGrade: 'bg-emerald-50/90 border border-emerald-200 text-emerald-900 text-emerald-950',
      statCardAttendance: 'bg-teal-50/90 border border-teal-200 text-teal-900 text-teal-950',
      statCardRank: 'bg-emerald-50/90 border border-emerald-200 text-emerald-900 text-emerald-950',
      remarksLabel: 'text-emerald-950',
      remarksText: 'text-emerald-700',
      signatureBorder: 'border-emerald-300',
      signatureText: 'text-emerald-900'
    }
  },

  warm_amber: {
    key: 'warm_amber',
    templateCode: 'cbse_warm_amber',
    templateId: 7,
    name: 'Soft Peach Amber',
    displayName: 'Soft Peach Amber',
    subtitle: 'Deep forest green and rose copper accents with crisp pure white sheet and soft sage gridlines.',
    tag: 'Peach & Honey Pastel',
    badgeClass: 'bg-[#F3F8F5] text-[#0F3D32] border-[#C4D7CE]',
    swatches: {
      primary: '#0F3D32', // Deep Forest Green
      secondary: '#D97746', // Rose Copper / Terracotta
      accent: '#DCE8E2', // Soft muted sage green header
      lightBg: '#FFFFFF', // Pure clean white sheet
      border: '#C4D7CE', // Sage grid/card border
      borderLeft: '#D97746', // Copper left accent stripe
      labelColor: '#0F3D32',
      textColor: '#FFFFFF',
      canvasColor: '#E6ECE9',
    },
    styles: {
      cardBg: '#FFFFFF',
      outerBorder: '6px double #0F3D32',
      headerBorder: 'border-b-2 border-[#0F3D32]',
      schoolLogoBorder: 'border-2 border-[#D97746] bg-[#0F3D32] text-white',
      schoolNameText: 'text-[#0F3D32]',
      schoolAddressText: 'text-[#475569]',
      examBanner: 'bg-[#0F3D32] text-white border border-[#0F3D32] rounded-md',
      studentTableBorder: 'border border-[#C4D7CE] bg-white',
      studentCellBorder: 'border-[#C4D7CE]',
      studentLabelBg: 'bg-[#F3F7F5] text-[#0F3D32]',
      studentValueText: 'text-[#0F3D32]',
      marksTableBorder: 'border border-[#C4D7CE] bg-white',
      marksHeaderBg1: 'bg-[#DCE8E2] text-[#0F3D32] border-b border-[#C4D7CE]',
      marksHeaderBg2: 'bg-[#F3F7F5] text-[#0F3D32] border-b border-[#C4D7CE]',
      marksHeaderDivider: 'border-r border-[#C4D7CE]',
      marksSubHeaderDivider: 'border-r border-[#C4D7CE]',
      marksCellBorder: 'border-[#C4D7CE]',
      marksCellText: 'text-[#0F3D32]',
      marksRowEvenBg: 'bg-white',
      marksRowOddBg: 'bg-white',
      marksGradeAccentText: 'text-[#D97746]',
      marksTotalRowBg: 'bg-[#F3F7F5] text-[#0F3D32]',
      marksTotalRowBorder: 'border-t-2 border-[#0F3D32]',
      statCardTotal: 'bg-white border border-[#C4D7CE] text-[#475569]',
      statCardPercentage: 'bg-white border border-[#C4D7CE] text-[#475569]',
      statCardGrade: 'bg-white border border-[#C4D7CE] text-[#475569]',
      statCardAttendance: 'bg-white border border-[#C4D7CE] text-[#475569]',
      statCardRank: 'bg-white border border-[#C4D7CE] text-[#475569]',
      statCardValueText: 'text-[#0F3D32]',
      statCardGradeValueText: 'text-[#D97746]',
      remarksBox: 'mt-2.5 bg-[#F3F8F5] border border-[#C4D7CE] border-l-4 border-l-[#D97746] px-3.5 py-2 rounded-lg',
      remarksLabel: 'text-[#0F3D32]',
      remarksText: 'text-[#0F3D32]',
      signatureBorder: 'border-[#0F3D32]',
      signatureText: 'text-[#0F3D32]'
    }
  },

  burgundy_plum: {
    key: 'burgundy_plum',
    templateCode: 'cbse_burgundy_plum',
    templateId: 8,
    name: 'Soft Rose Plum',
    displayName: 'Soft Rose Plum',
    subtitle: 'Light blush rose double border with delicate mauve styling and soft lavender highlights.',
    tag: 'Blush & Rose Pastel',
    badgeClass: 'bg-pink-50 text-pink-800 border-pink-200',
    swatches: {
      primary: '#f472b6', // Pink 400 (very soft light blush rose)
      secondary: '#f9a8d4', // Pink 300
      accent: '#fbcfe8', // Pink 200
      lightBg: '#fdf2f8', // Pink 50
      border: '#fbcfe8', // Pink 200
    },
    styles: {
      outerBorder: '6px double #f472b6',
      headerBorder: 'border-b-2 border-pink-300',
      schoolLogoBorder: 'border-2 border-pink-400 text-pink-800',
      schoolNameText: 'text-pink-950',
      schoolAddressText: 'text-slate-500',
      examBanner: 'border-y border-pink-200 text-pink-900 bg-pink-50/50',
      studentTableBorder: 'border border-pink-200',
      studentCellBorder: 'border-pink-100',
      studentLabelBg: 'bg-pink-50/80',
      studentValueText: 'text-slate-800',
      marksTableBorder: 'border border-pink-300',
      marksHeaderBg1: 'bg-pink-100 text-pink-950 font-bold',
      marksHeaderBg2: 'bg-pink-50 text-pink-900 font-bold',
      marksHeaderDivider: 'border-r border-pink-200',
      marksSubHeaderDivider: 'border-r border-pink-200',
      marksCellBorder: 'border-pink-100',
      marksCellText: 'text-slate-800',
      marksTotalRowBg: 'bg-pink-50/80',
      marksTotalRowBorder: 'border-t-2 border-pink-300',
      statCardTotal: 'bg-pink-50/90 border border-pink-200 text-pink-900 text-pink-950',
      statCardPercentage: 'bg-purple-50/90 border border-purple-200 text-purple-900 text-purple-950',
      statCardGrade: 'bg-pink-50/90 border border-pink-200 text-pink-900 text-pink-950',
      statCardAttendance: 'bg-purple-50/90 border border-purple-200 text-purple-900 text-purple-950',
      statCardRank: 'bg-pink-50/90 border border-pink-200 text-pink-900 text-pink-950',
      remarksLabel: 'text-pink-950',
      remarksText: 'text-pink-700',
      signatureBorder: 'border-pink-300',
      signatureText: 'text-pink-900'
    }
  },

  ocean_teal: {
    key: 'ocean_teal',
    templateCode: 'cbse_ocean_teal',
    templateId: 9,
    name: 'Dark Black',
    displayName: 'Dark Black',
    subtitle: 'Report card in exact Manage Finance container color (#FAFAFA) with crisp dark black borders on all tables.',
    tag: 'Dark Black',
    badgeClass: 'bg-[#fafafa] text-black border-black/40',
    swatches: {
      primary: '#000000', // Crisp dark black borders
      secondary: '#fafafa', // Exact Manage Finance container zinc-50 hex
      accent: '#27272a', // Dark zinc accent
      lightBg: '#fafafa', // Exact Manage Finance container hex code (#fafafa)
      border: '#000000', // Dark black border
      borderLeft: '#000000', // Dark black line
      labelColor: '#000000', // Dark black text
      textColor: '#ffffff', // White 'A' on Dark Black chip
      canvasColor: '#fafafa', // Report Card Canvas Color (#fafafa)
    },
    styles: {
      cardBg: '#fafafa', // Exact Manage Finance container color (#fafafa / zinc-50) - pristine 0% yellow
      outerBorder: '6px double #000000', // Solid dark black double border
      headerBorder: 'border-b-2 border-black',
      schoolLogoBorder: 'border-2 border-black text-black',
      schoolNameText: 'text-black font-bold',
      schoolAddressText: 'text-zinc-800 font-semibold',
      examBanner: 'border-y-2 border-black text-black bg-zinc-100 font-bold',
      studentTableBorder: 'border-2 border-black',
      studentCellBorder: 'border-black',
      studentLabelBg: 'bg-zinc-100 font-bold',
      studentValueText: 'text-black font-bold',
      marksTableBorder: 'border-2 border-black',
      marksHeaderBg1: 'bg-zinc-200 text-black font-bold border-b border-black',
      marksHeaderBg2: 'bg-zinc-100 text-black font-bold border-b border-black',
      marksHeaderDivider: 'border-r border-black',
      marksSubHeaderDivider: 'border-r border-black',
      marksCellBorder: 'border-black',
      marksCellText: 'text-black font-bold',
      marksTotalRowBg: 'bg-zinc-200 font-bold',
      marksTotalRowBorder: 'border-t-2 border-black',
      statCardTotal: 'bg-zinc-100 border-2 border-black text-black font-bold',
      statCardPercentage: 'bg-zinc-100 border-2 border-black text-black font-bold',
      statCardGrade: 'bg-zinc-100 border-2 border-black text-black font-bold',
      statCardAttendance: 'bg-zinc-100 border-2 border-black text-black font-bold',
      statCardRank: 'bg-zinc-100 border-2 border-black text-black font-bold',
      remarksLabel: 'text-black font-bold',
      remarksText: 'text-black font-semibold',
      signatureBorder: 'border-black border-b-2',
      signatureText: 'text-black font-bold'
    }
  }
};

export const TEMPLATE_CODE_TO_THEME_KEY = {
  cbse_classic: 'classic',
  cbse_royal_blue: 'royal_blue',
  cbse_emerald_green: 'emerald_green',
  cbse_warm_amber: 'warm_amber',
  cbse_burgundy_plum: 'burgundy_plum',
  cbse_ocean_teal: 'ocean_teal'
};

export const TEMPLATE_ID_TO_THEME_KEY = {
  2: 'classic',
  5: 'royal_blue',
  6: 'emerald_green',
  7: 'warm_amber',
  8: 'burgundy_plum',
  9: 'ocean_teal'
};

export function resolveReportCardTheme(colorTheme, templateCode, templateId) {
  if (colorTheme && REPORT_CARD_THEMES[colorTheme]) {
    return REPORT_CARD_THEMES[colorTheme];
  }
  if (templateCode && TEMPLATE_CODE_TO_THEME_KEY[templateCode]) {
    return REPORT_CARD_THEMES[TEMPLATE_CODE_TO_THEME_KEY[templateCode]];
  }
  if (templateId && TEMPLATE_ID_TO_THEME_KEY[templateId]) {
    return REPORT_CARD_THEMES[TEMPLATE_ID_TO_THEME_KEY[templateId]];
  }
  return REPORT_CARD_THEMES.classic;
}

/**
 * Static Rich Preview Data for Live Report Card Theme Preview
 * Contains exactly 10 subjects across all 6 tests:
 * First Term Examinations (100 marks: 30, 30, 40)
 * Second Term Examinations (100 marks: 30, 30, 40)
 */
export const STATIC_FINAL_REPORT_PREVIEW_DATA = {
  is_final_session_report: true,
  student: {
    id: 101,
    name: 'AARAV SHARMA',
    student_name: 'AARAV SHARMA',
    roll_no: '01',
    admission_no: 'SR-2026-104',
    class_name: 'Class 5',
    section: 'A',
    class_section: 'A',
    father_name: 'Vikram Sharma',
    mother_name: 'Meenakshi Sharma',
    dob: '12/04/2016'
  },
  school: {
    name: 'SPLENDID PUBLIC SCHOOL',
    address: 'MAIN CAMPUS, CIVIL LINES',
    logo_path: null
  },
  academic_year: {
    name: '2026–2027'
  },
  exam: {
    name: 'FINAL ACADEMIC REPORT CARD',
    is_final_session_report: true,
    type: 'Annual Session Summary'
  },
  terminals: [
    {
      id: 'term_1',
      name: 'First Term Examinations',
      sub_tests: [
        { id: 't1_ut1', name: 'Unit Test 1', max_marks: 30 },
        { id: 't1_ut2', name: 'Unit Test 2', max_marks: 30 },
        { id: 't1_ut3', name: 'Unit Test 3', max_marks: 40 }
      ]
    },
    {
      id: 'term_2',
      name: 'Second Term Examinations',
      sub_tests: [
        { id: 't2_ut1', name: 'Unit Test 1', max_marks: 30 },
        { id: 't2_ut2', name: 'Unit Test 2', max_marks: 30 },
        { id: 't2_ut3', name: 'Unit Test 3', max_marks: 40 }
      ]
    }
  ],
  subjects: [
    {
      subject_name: 'English Language',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 35, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 37, max_marks: 40 }
          }
        }
      },
      grade: 'A'
    },
    {
      subject_name: 'Hindi Literature',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 25, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 34, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 36, max_marks: 40 }
          }
        }
      },
      grade: 'A'
    },
    {
      subject_name: 'Mathematics',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 38, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 30, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 39, max_marks: 40 }
          }
        }
      },
      grade: 'A+'
    },
    {
      subject_name: 'Science & Technology',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 36, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 37, max_marks: 40 }
          }
        }
      },
      grade: 'A'
    },
    {
      subject_name: 'Social Studies',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 24, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 25, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 33, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 25, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 35, max_marks: 40 }
          }
        }
      },
      grade: 'B+'
    },
    {
      subject_name: 'Sanskrit',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 36, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 36, max_marks: 40 }
          }
        }
      },
      grade: 'A'
    },
    {
      subject_name: 'Computer Applications',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 39, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 30, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 39, max_marks: 40 }
          }
        }
      },
      grade: 'A+'
    },
    {
      subject_name: 'Environmental Studies',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 25, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 35, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 26, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 36, max_marks: 40 }
          }
        }
      },
      grade: 'A'
    },
    {
      subject_name: 'General Knowledge',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 27, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 37, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 38, max_marks: 40 }
          }
        }
      },
      grade: 'A+'
    },
    {
      subject_name: 'Moral Science & Ethics',
      terminals: {
        'First Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 28, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 38, max_marks: 40 }
          }
        },
        'Second Term Examinations': {
          sub_tests: {
            'Unit Test 1': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 2': { marks_obtained: 29, max_marks: 30 },
            'Unit Test 3': { marks_obtained: 38, max_marks: 40 }
          }
        }
      },
      grade: 'A+'
    }
  ],
  summary: {
    total_obtained: 1822,
    total_max: 2000,
    percentage: 91.1,
    grade: 'A+',
    class_rank: '1',
    attendance: {
      attendance_rate: 96
    },
    result: 'PASS',
    teacher_remark: 'Outstanding academic performance throughout the session! Demonstrates exemplary dedication, discipline, and leadership.'
  }
};
