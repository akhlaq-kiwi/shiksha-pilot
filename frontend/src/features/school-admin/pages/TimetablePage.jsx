import React, { useState, useEffect, useRef } from 'react';
import { useNavigate } from 'react-router-dom';
import { Calendar, ChevronLeft, ChevronRight, Plus, Edit, Trash2, ShieldAlert, CheckCircle2, Lock, MoreVertical, RefreshCw, UserPlus, Users, FileText, Download, Printer, Loader2, ChevronDown } from 'lucide-react';
import { Button } from '../../../common/ui/button';
import { Card, CardHeader, CardTitle, CardContent } from '../../../common/ui/card';
import { Input } from '../../../common/ui/input';
import { Dialog } from '../../../common/ui/dialog';
import { DropdownMenu, DropdownItem } from '../../../common/ui/DropdownMenu';
import { schoolService } from '../../../common/services/schoolService';
import { schoolAdminService } from '../../../common/services/schoolAdminService';
import { useAcademicYear } from '../../../common/contexts/AcademicYearContext';
import { useToast } from '../../../common/components/Toast';
import html2pdf from 'html2pdf.js';
import { getClassIndex, getShortClassName } from '../../../common/constants/predefinedClasses';

const CustomSelect = ({
  value,
  onChange,
  options = [],
  placeholder = "Select...",
  disabled = false,
  className = "",
  buttonClassName = "",
  dropdownClassName = "",
  onOpenChange
}) => {
  const [isOpen, setIsOpen] = useState(false);
  const containerRef = useRef(null);

  const selectedOption = options.find(o => String(o.value) === String(value));

  const toggleOpen = () => {
    if (disabled) return;
    const next = !isOpen;
    setIsOpen(next);
    onOpenChange?.(next);
  };

  useEffect(() => {
    const handleClickOutside = (e) => {
      if (containerRef.current && !containerRef.current.contains(e.target)) {
        setIsOpen(false);
        onOpenChange?.(false);
      }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, [onOpenChange]);

  return (
    <div ref={containerRef} className={`relative ${isOpen ? 'z-50' : 'z-10'} ${className}`}>
      <button
        type="button"
        disabled={disabled}
        onClick={toggleOpen}
        className={`flex h-10 items-center justify-between gap-2.5 rounded-full border border-border bg-surface px-4 py-2 text-xs font-bold text-text-primary shadow-2xs outline-none focus:outline-none focus:ring-0 focus-visible:ring-0 focus:border-border focus-visible:border-border active:outline-none select-none transition-colors min-w-[150px] ${
          disabled ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer hover:border-border-strong'
        } ${buttonClassName}`}
      >
        <span className="truncate">
          {selectedOption ? selectedOption.label : placeholder}
        </span>
        <ChevronDown className={`h-4 w-4 text-text-muted transition-transform duration-200 flex-shrink-0 ml-1 ${isOpen ? 'rotate-180' : ''}`} />
      </button>

      {isOpen && !disabled && (
        <div className={`absolute left-0 right-0 top-full mt-1.5 min-w-[160px] rounded-2xl border border-border bg-surface shadow-2xl z-50 overflow-hidden animate-in fade-in duration-150 ${dropdownClassName}`}>
          <div className="max-h-60 overflow-y-auto p-1.5 space-y-0.5 scrollbar-thin">
            {options.map((opt) => {
              const isSelected = String(opt.value) === String(value);
              return (
                <button
                  key={opt.value}
                  type="button"
                  onClick={() => {
                    onChange(String(opt.value));
                    setIsOpen(false);
                  }}
                  className={`w-full text-left px-3.5 py-2 rounded-xl text-xs font-semibold outline-none focus:outline-none select-none transition-colors cursor-pointer hover:bg-[#FAF6EC] dark:hover:bg-zinc-900/50 ${isSelected ? 'text-primary font-bold' : 'text-text-primary'}`}
                >
                  {opt.label}
                </button>
              );
            })}
          </div>
        </div>
      )}
    </div>
  );
};

const getLocalDateStr = () => {
  const d = new Date();
  const year = d.getFullYear();
  const month = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
};

const getWeekDates = (baseDateStr) => {
  if (!baseDateStr) return {};
  const [year, month, day] = baseDateStr.split('-').map(Number);
  const baseDate = new Date(year, month - 1, day);
  const dayOfWeek = baseDate.getDay();
  const diffToMonday = dayOfWeek === 0 ? -6 : 1 - dayOfWeek;
  const monday = new Date(baseDate);
  monday.setDate(baseDate.getDate() + diffToMonday);
  
  const days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const dates = {};
  days.forEach((dayName, idx) => {
    const d = new Date(monday);
    d.setDate(monday.getDate() + idx);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const dateNum = String(d.getDate()).padStart(2, '0');
    dates[dayName] = `${y}-${m}-${dateNum}`;
  });
  return dates;
};

export default function TimetablePage() {
  const navigate = useNavigate();
  const { currentYear, isReadOnly } = useAcademicYear();
  const toast = useToast();

  // Navigation states
  const [selectedClassId, setSelectedClassId] = useState('');
  const [classes, setClasses] = useState([]);
  const [currentDate, setCurrentDate] = useState(getLocalDateStr);

  // Timetable resolved structure
  const [timetableData, setTimetableData] = useState({});
  const [periodConfigs, setPeriodConfigs] = useState([]);
  const [staff, setStaff] = useState([]);
  const [subjects, setSubjects] = useState([]);
  const [allTimetableEntries, setAllTimetableEntries] = useState([]);
  const [holidays, setHolidays] = useState([]);

  // Load state
  const [loading, setLoading] = useState(false);
  const [actionLoading, setActionLoading] = useState(null);
  const [error, setError] = useState('');
  const [formErrors, setFormErrors] = useState({});
  const [checkingPrereqs, setCheckingPrereqs] = useState(true);
  const [hasSchoolSubjects, setHasSchoolSubjects] = useState(false);

  // Dialog states
  const [isSubjectModalOpen, setIsSubjectModalOpen] = useState(false);
  const [isBackupModalOpen, setIsBackupModalOpen] = useState(false);
  const [isReplaceModalOpen, setIsReplaceModalOpen] = useState(false);
  const [isDeleteConfirmOpen, setIsDeleteConfirmOpen] = useState(false);
  const [isPeriodActionsOpen, setIsPeriodActionsOpen] = useState(false);

  // Active items for actions
  const [activeTimetableItem, setActiveTimetableItem] = useState(null);
  const [activeDate, setActiveDate] = useState('');
  const [subjectToDelete, setSubjectToDelete] = useState(null);

  // Form states
  const subjectInputRef = useRef(null);
  const [newSubject, setNewSubject] = useState({ id: '', name: '' });
  const [subjectError, setSubjectError] = useState('');
  const [deleteError, setDeleteError] = useState('');
  const [modalClassId, setModalClassId] = useState('');
  const [modalSubjects, setModalSubjects] = useState([]);
  const [backupTeacherId, setBackupTeacherId] = useState('');
  const [replaceTeacherId, setReplaceTeacherId] = useState('');
  const [periodToDelete, setPeriodToDelete] = useState(null);
  const [isSelectionMode, setIsSelectionMode] = useState(false);
  const [selectedDays, setSelectedDays] = useState([]);
  const [timetableSettings, setTimetableSettings] = useState(null);
  const [copiedSchedule, setCopiedSchedule] = useState(null);
  const [isPasteConfirmOpen, setIsPasteConfirmOpen] = useState(false);
  const [pasteDestinationDay, setPasteDestinationDay] = useState('');
  const [isDeleteDayConfirmOpen, setIsDeleteDayConfirmOpen] = useState(false);
  const [dayToDelete, setDayToDelete] = useState('');
  const [activeDropdownDay, setActiveDropdownDay] = useState(null);

  // Inline forms for adding period per day
  const [addPeriodForm, setAddPeriodForm] = useState({
    Monday: { subject_id: '', teacher_id: '' },
    Tuesday: { subject_id: '', teacher_id: '' },
    Wednesday: { subject_id: '', teacher_id: '' },
    Thursday: { subject_id: '', teacher_id: '' },
    Friday: { subject_id: '', teacher_id: '' },
    Saturday: { subject_id: '', teacher_id: '' }
  });

  // Load initial options and check prerequisites
  useEffect(() => {
    const initPage = async () => {
      setCheckingPrereqs(true);
      setError('');
      try {
        const [classList, settings, subjectsList, holidaysList] = await Promise.all([
          schoolService.getClasses().catch(err => {
            console.error(err);
            return [];
          }),
          schoolAdminService.getTimetableSettings().catch(err => {
            console.error(err);
            return null;
          }),
          schoolAdminService.getSubjects().catch(err => {
            console.error(err);
            return [];
          }),
          schoolService.getHolidays().catch(err => {
            console.error(err);
            return [];
          })
        ]);

        const rawClasses = classList || [];
        const uniqueClassesMap = new Map();
        rawClasses.forEach(c => {
          const shortName = getShortClassName(c.name);
          const key = `${shortName}_${c.section || ''}`;
          if (!uniqueClassesMap.has(key)) {
            uniqueClassesMap.set(key, c);
          }
        });
        const sortedClassesList = Array.from(uniqueClassesMap.values()).sort((a, b) => getClassIndex(a.name) - getClassIndex(b.name));
        setClasses(sortedClassesList);
        setHolidays(holidaysList || []);
        
        const hasSubjects = subjectsList && subjectsList.length > 0;
        setHasSchoolSubjects(hasSubjects);
        setModalSubjects(subjectsList || []);
        
        setTimetableSettings(settings || null);

        if (sortedClassesList.length > 0) {
          setSelectedClassId(String(sortedClassesList[0].id));
        }

        const staffList = await schoolService.getStaff({ date: currentDate }).catch(err => {
          console.error(err);
          return [];
        });
        setStaff(staffList || []);

      } catch (err) {
        console.error(err);
        setError('Failed to check timetable prerequisites.');
      } finally {
        setCheckingPrereqs(false);
      }
    };
    initPage();
  }, []);

  // Fetch timetable when class or date changes, guarded by prerequisites
  useEffect(() => {
    if (selectedClassId && timetableSettings && hasSchoolSubjects) {
      loadTimetable();
      loadPeriodConfigs();
      loadSubjects();
      loadStaff();
    }
  }, [selectedClassId, currentDate, timetableSettings, hasSchoolSubjects]);

  const loadTimetableSettings = async () => {
    try {
      const settings = await schoolAdminService.getTimetableSettings();
      setTimetableSettings(settings || null);
    } catch (err) {
      console.error(err);
    }
  };

  const loadStaff = async () => {
    if (!currentDate) return;
    try {
      const list = await schoolService.getStaff({ date: currentDate });
      setStaff(list || []);
    } catch (err) {
      console.error(err);
    }
  };

  const loadSubjects = async () => {
    if (!selectedClassId) return;
    try {
      const list = await schoolAdminService.getSubjects({ class_id: selectedClassId });
      setSubjects(list || []);
    } catch (err) {
      console.error(err);
    }
  };

  const loadPeriodConfigs = async () => {
    try {
      const list = await schoolAdminService.getPeriodConfigurations({ date: currentDate });
      setPeriodConfigs(list || []);
    } catch (err) {
      console.error(err);
    }
  };

  const loadTimetable = async (silent = false) => {
    if (!silent) {
      setLoading(true);
    }
    setError('');
    try {
      const data = await schoolAdminService.getTimetable({
        class_id: selectedClassId,
        date: currentDate
      });
      setTimetableData(data || {});

      // Query school-wide timetable to check occupancy
      const allEntries = await schoolAdminService.getTimetable({
        date: currentDate
      });
      setAllTimetableEntries(allEntries || []);
    } catch (err) {
      console.error(err);
      setError('Failed to load timetable.');
    } finally {
      if (!silent) {
        setLoading(false);
      }
    }
  };

  // Helper: format local date strings safely
  const formatLocalDate = (dateStr) => {
    if (!dateStr) return '';
    const [year, month, day] = dateStr.split('-');
    const dateObj = new Date(year, month - 1, day);
    return dateObj.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  };

  // Navigation handlers
  const handlePrevWeek = () => {
    const d = new Date(currentDate);
    d.setDate(d.getDate() - 7);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    setCurrentDate(`${y}-${m}-${day}`);
  };

  const handleNextWeek = () => {
    const d = new Date(currentDate);
    d.setDate(d.getDate() + 7);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    setCurrentDate(`${y}-${m}-${day}`);
  };

  // Check if a resolved Sunday is in the past
  const checkIsPastWeek = () => {
    if (!currentDate) return false;
    const weekDates = getWeekDates(currentDate);
    if (!weekDates.Monday) return false;
    const [year, month, day] = weekDates.Monday.split('-').map(Number);
    const sunday = new Date(year, month - 1, day);
    sunday.setDate(sunday.getDate() + 6);
    const y = sunday.getFullYear();
    const m = String(sunday.getMonth() + 1).padStart(2, '0');
    const dateNum = String(sunday.getDate()).padStart(2, '0');
    const sundayDateStr = `${y}-${m}-${dateNum}`;
    return sundayDateStr < getLocalDateStr();
  };

  const isWeekLocked = checkIsPastWeek() || isReadOnly;

  // Add Period to a day card
  const handleAddPeriod = async (dayName) => {
    const form = addPeriodForm[dayName];
    if (!form.subject_id || !form.teacher_id) {
      setFormErrors(prev => ({
        ...prev,
        [dayName]: 'Please select both a Subject and a Teacher.'
      }));
      return;
    }

    const currentPeriods = timetableData[dayName]?.periods || [];
    const scheduledNums = currentPeriods.map(p => p.period_number);
    const availableConfig = periodConfigs.find(c => !scheduledNums.includes(c.period_number));

    if (!availableConfig) {
      setError("Cannot add more periods. All configured slots for this day are already scheduled.");
      return;
    }
    const nextPeriodNum = availableConfig.period_number;

    setActionLoading('add-' + dayName);
    setError('');
    try {
      await schoolAdminService.createTimetableEntry({
        class_id: parseInt(selectedClassId),
        subject_id: parseInt(form.subject_id),
        teacher_id: parseInt(form.teacher_id),
        day_of_week: dayName,
        period_number: nextPeriodNum,
        start_date: timetableData[dayName].date
      });
      setFormErrors(prev => ({
        ...prev,
        [dayName]: ''
      }));
      setAddPeriodForm(prev => ({
        ...prev,
        [dayName]: { subject_id: '', teacher_id: '' }
      }));
      await loadTimetable(true);
      await loadStaff(); // Reload workloads
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || 'Failed to add timetable period.');
    } finally {
      setActionLoading(null);
    }
  };

  // Delete Period
  const handleDeletePeriod = async (id, dayDate) => {
    setActionLoading('modal');
    setError('');
    try {
      await schoolAdminService.deleteTimetableEntry(id, { date: dayDate });
      await loadTimetable();
      await loadStaff(); // Reload workloads
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || 'Failed to delete period.');
    } finally {
      setActionLoading(null);
    }
  };

  // Backup Teacher action
  const handleAssignBackup = async () => {
    if (!backupTeacherId) {
      setError('Please select a backup teacher.');
      return;
    }

    setActionLoading('modal');
    setError('');
    try {
      await schoolAdminService.assignBackupTeacher({
        timetable_id: activeTimetableItem.id,
        date: activeDate,
        backup_teacher_id: parseInt(backupTeacherId)
      });
      setIsBackupModalOpen(false);
      setBackupTeacherId('');
      await loadTimetable();
      await loadStaff();
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || 'Failed to assign backup teacher.');
    } finally {
      setActionLoading(null);
    }
  };

  // Replace Teacher permanently
  const handleReplaceTeacher = async () => {
    if (!replaceTeacherId) {
      setError('Please select a replacement teacher.');
      return;
    }

    setActionLoading('modal');
    setError('');
    try {
      await schoolAdminService.replaceTeacher({
        timetable_id: activeTimetableItem.id,
        date: activeDate,
        new_teacher_id: parseInt(replaceTeacherId)
      });
      setIsReplaceModalOpen(false);
      setReplaceTeacherId('');
      await loadTimetable();
      await loadStaff();
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || 'Failed to replace teacher.');
    } finally {
      setActionLoading(null);
    }
  };

  // Publish all draft days for the class at once (sends 1 notification)
  const handlePublishAllDraftDays = async (dateStr) => {
    if (!selectedClassId) return;
    setActionLoading('publish-all');
    setError('');
    try {
      await schoolAdminService.publishTimetable({
        class_id: parseInt(selectedClassId, 10),
        date: dateStr || currentDate
      });
      await loadTimetable();
      await loadStaff();
      toast.success('Draft timetable schedules published successfully!');
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || 'Failed to publish timetable.');
    } finally {
      setActionLoading(null);
    }
  };

  const handleToggleSelectionMode = () => {
    if (isSelectionMode) {
      setIsSelectionMode(false);
      setSelectedDays([]);
    } else {
      setIsSelectionMode(true);
      setSelectedDays([]);
    }
  };

  const handleToggleDaySelection = (dayName) => {
    setSelectedDays(prev => 
      prev.includes(dayName) 
        ? prev.filter(d => d !== dayName) 
        : [...prev, dayName]
    );
  };

  const handleDownloadPDF = () => {
    const element = document.getElementById('timetable-print-area');
    if (!element) return;

    const opt = {
      margin: 15,
      filename: `Timetable_Schedule_${classes.find(c => String(c.id) === String(selectedClassId))?.name || 'Class'}.pdf`,
      image: { type: 'jpeg', quality: 0.98 },
      html2canvas: { scale: 2, useCORS: true },
      jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
      pagebreak: { mode: ['css', 'avoid-all'] }
    };

    html2pdf().from(element).set(opt).save().then(() => {
      setIsSelectionMode(false);
      setSelectedDays([]);
    });
  };

  const handlePrintSchedule = () => {
    const printContent = document.getElementById('timetable-print-area').innerHTML;
    const iframe = document.createElement('iframe');
    iframe.style.position = 'fixed';
    iframe.style.right = '0';
    iframe.style.bottom = '0';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = '0';
    document.body.appendChild(iframe);

    const doc = iframe.contentWindow.document;
    doc.open();
    doc.write('<html><head><title>Print Timetable Schedule</title>');
    Array.from(document.querySelectorAll('link[rel="stylesheet"], style')).forEach(el => {
      doc.write(el.outerHTML);
    });
    doc.write(`
      <style>
        @page {
          size: auto;
          margin: 0mm;
        }
        body {
          background-color: white !important;
          color: black !important;
          padding: 40px !important;
        }
        .page-break-inside-avoid {
          page-break-inside: avoid !important;
          break-inside: avoid !important;
        }
      </style>
    </head>
    <body class="bg-white text-black">
      <div class="space-y-6">
        ${printContent}
      </div>
    </body>
    </html>
    `);
    doc.close();

    iframe.contentWindow.focus();
    setTimeout(() => {
      iframe.contentWindow.print();
      document.body.removeChild(iframe);
      setIsSelectionMode(false);
      setSelectedDays([]);
    }, 500);
  };

  const handleCopySchedule = (dayName) => {
    setError('');
    const periods = timetableData[dayName]?.periods || [];
    if (periods.length === 0) {
      setError('Cannot copy an empty schedule.');
      return;
    }
    setCopiedSchedule({
      classId: selectedClassId,
      dayName: dayName,
      periods: periods
    });
    toast.success('Schedule copied successfully.');
  };

  const handleOpenPasteConfirm = (dayName) => {
    setError('');
    if (!copiedSchedule) {
      setError('No copied schedule found.');
      return;
    }
    if (String(copiedSchedule.classId) !== String(selectedClassId)) {
      setError('This schedule belongs to another class and cannot be pasted here.');
      return;
    }
    setPasteDestinationDay(dayName);
    setIsPasteConfirmOpen(true);
  };

  const handlePasteSchedule = async () => {
    if (!copiedSchedule || !pasteDestinationDay) return;

    setActionLoading('paste');
    setError('');
    setIsPasteConfirmOpen(false);

    try {
      const destDate = timetableData[pasteDestinationDay]?.date;
      if (!destDate) {
        throw new Error('Destination date not found.');
      }

      await schoolAdminService.pasteTimetableSchedule({
        class_id: parseInt(selectedClassId),
        source_day: copiedSchedule.dayName,
        destination_day: pasteDestinationDay,
        destination_date: destDate
      });

      setPasteDestinationDay('');
      await loadTimetable();
      await loadStaff(); // Reload workloads instantly
      toast.success('Schedule pasted successfully.');
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || 'Failed to paste schedule.');
    } finally {
      setActionLoading(null);
    }
  };

  const handleOpenDeleteDayConfirm = (dayName) => {
    setError('');
    setDayToDelete(dayName);
    setIsDeleteDayConfirmOpen(true);
  };

  const handleDeleteDayTimetable = async () => {
    if (!dayToDelete || !selectedClassId) return;
    const weekDates = getWeekDates(currentDate);
    const dateStr = timetableData[dayToDelete]?.date || weekDates[dayToDelete] || '';

    setActionLoading('delete-day-' + dayToDelete);
    setError('');
    setIsDeleteDayConfirmOpen(false);

    try {
      await schoolAdminService.deleteDayTimetable({
        class_id: parseInt(selectedClassId, 10),
        day_of_week: dayToDelete,
        date: dateStr
      });
      toast.success(`Timetable for ${dayToDelete} deleted successfully.`);
      setDayToDelete('');
      await loadTimetable();
      await loadStaff();
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || err.message || `Failed to delete timetable for ${dayToDelete}.`);
    } finally {
      setActionLoading(null);
    }
  };

  const handleOpenSubjectModal = async () => {
    setNewSubject({ id: '', name: '' });
    setSubjectError('');
    try {
      const list = await schoolAdminService.getSubjects();
      setModalSubjects(list || []);
    } catch (err) {
      console.error(err);
    }
    setIsSubjectModalOpen(true);
    setTimeout(() => {
      subjectInputRef.current?.focus();
    }, 100);
  };

  // Subject Management Dialog Action
  const handleSaveSubject = async () => {
    const rawInput = newSubject.name.trim();
    if (!rawInput) {
      setSubjectError('Subject name is required.');
      return;
    }

    if (newSubject.id) {
      // Single subject editing
      const trimmedName = rawInput.replace(/,/g, '').trim();
      if (!trimmedName) {
        setSubjectError('Subject name is required.');
        return;
      }
      const exists = modalSubjects.some(s => s.name.toLowerCase() === trimmedName.toLowerCase() && s.id !== newSubject.id);
      if (exists) {
        setSubjectError('This subject already exists.');
        return;
      }

      setActionLoading('modal');
      setSubjectError('');
      try {
        await schoolAdminService.updateSubject(newSubject.id, { name: trimmedName });
        setNewSubject({ id: '', name: '' });
        const list = await schoolAdminService.getSubjects();
        setModalSubjects(list || []);
        setHasSchoolSubjects(list && list.length > 0);
        await loadSubjects();
      } catch (err) {
        console.error(err);
        setSubjectError(err.response?.data?.message || err.message || 'Failed to save subject.');
      } finally {
        setActionLoading(null);
        setTimeout(() => {
          subjectInputRef.current?.focus();
        }, 50);
      }
    } else {
      // Bulk or single subject creation via comma separation
      const names = rawInput.split(',').map(n => n.trim()).filter(Boolean);
      if (names.length === 0) {
        setSubjectError('Subject name is required.');
        return;
      }

      // Filter out duplicate subject names (case-insensitive)
      const uniqueNamesInput = [];
      names.forEach(n => {
        if (!uniqueNamesInput.some(u => u.toLowerCase() === n.toLowerCase())) {
          uniqueNamesInput.push(n);
        }
      });

      const toCreate = uniqueNamesInput.filter(
        n => !modalSubjects.some(s => s.name.toLowerCase() === n.toLowerCase())
      );

      if (toCreate.length === 0) {
        setSubjectError(uniqueNamesInput.length === 1 ? 'This subject already exists.' : 'All specified subjects already exist.');
        return;
      }

      setActionLoading('modal');
      setSubjectError('');
      try {
        for (const name of toCreate) {
          await schoolAdminService.createSubject({ name });
        }
        setNewSubject({ id: '', name: '' });
        const list = await schoolAdminService.getSubjects();
        setModalSubjects(list || []);
        setHasSchoolSubjects(list && list.length > 0);
        await loadSubjects();
      } catch (err) {
        console.error(err);
        setSubjectError(err.response?.data?.message || err.message || 'Failed to save subjects.');
      } finally {
        setActionLoading(null);
        setTimeout(() => {
          subjectInputRef.current?.focus();
        }, 50);
      }
    }
  };

  const handleDeleteSubject = async () => {
    if (!subjectToDelete) return;
    setActionLoading('modal');
    setDeleteError('');
    try {
      await schoolAdminService.deleteSubject(subjectToDelete.id);
      setIsDeleteConfirmOpen(false);
      setSubjectToDelete(null);
      const list = await schoolAdminService.getSubjects();
      setModalSubjects(list || []);
      setHasSchoolSubjects(list && list.length > 0);
      await loadSubjects();
    } catch (err) {
      console.error(err);
      setDeleteError(err.response?.data?.message || err.message || 'Failed to delete subject.');
    } finally {
      setActionLoading(null);
    }
  };

  const handlePeriodCardClick = (p, dateStr) => {
    setActiveTimetableItem(p);
    setActiveDate(dateStr);
    setIsPeriodActionsOpen(true);
  };

  // Helper: Get formatted timing for a period number from period configs
  const getPeriodTimingStr = (num) => {
    const conf = periodConfigs.find(c => c.period_number === num);
    if (!conf) return '';
    
    // Parse time to AM/PM format
    const formatTime = (timeStr) => {
      const [h, m] = timeStr.split(':');
      const hr = parseInt(h);
      const ampm = hr >= 12 ? 'PM' : 'AM';
      const formattedHr = hr % 12 || 12;
      return `${formattedHr}:${m} ${ampm}`;
    };

    return `${formatTime(conf.start_time)} – ${formatTime(conf.end_time)}`;
  };

  // Helper: Get formatted timing for the interval break
  const getIntervalTimingStr = () => {
    if (!timetableSettings || !periodConfigs || periodConfigs.length === 0) return '';
    const afterNum = parseInt(timetableSettings.interval_after_period, 10);
    const duration = parseInt(timetableSettings.interval_duration, 10);
    if (!afterNum || !duration) return '';

    const afterConf = periodConfigs.find(c => c.period_number === afterNum);
    const beforeConf = periodConfigs.find(c => c.period_number === afterNum + 1);

    const formatTime = (timeStr) => {
      const [h, m] = timeStr.split(':');
      const hr = parseInt(h);
      const ampm = hr >= 12 ? 'PM' : 'AM';
      const formattedHr = hr % 12 || 12;
      return `${formattedHr}:${m} ${ampm}`;
    };

    if (afterConf && beforeConf) {
      return `${formatTime(afterConf.end_time)} – ${formatTime(beforeConf.start_time)}`;
    }
    return '';
  };

  // Render Date range headers
  const getWeekRangeStr = () => {
    const weekDates = getWeekDates(currentDate);
    if (!weekDates.Monday || !weekDates.Saturday) return 'Loading range...';
    return `${formatLocalDate(weekDates.Monday)} – ${formatLocalDate(weekDates.Saturday)}`;
  };

  if (checkingPrereqs) {
    return (
      <div className="flex items-center justify-center min-h-[400px] w-full">
        <div className="flex flex-col items-center gap-3">
          <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary"></div>
          <p className="text-xs font-bold text-text-primary uppercase tracking-wider">LOADING TIMETABLE...</p>
        </div>
      </div>
    );
  }

  const isTimetableConfigured = !!timetableSettings;
  const showTimetable = isTimetableConfigured && hasSchoolSubjects;

  return (
    <div className="space-y-6 animate-in fade-in duration-300">
      
      {/* Top Header Section */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h2 className="text-3xl font-bold text-text-primary tracking-tight font-display uppercase">ACADEMIC TIMETABLE</h2>
          <p className="text-text-secondary text-sm mt-1">Manage weekly recurring schedules and track workloads.</p>
        </div>
        
        <div className="flex flex-wrap items-center gap-3">
          <Button 
            variant="outline"
            onClick={handleOpenSubjectModal}
            className="font-bold flex items-center gap-2 border border-border shadow-2xs hover:bg-zinc-50"
          >
            <Users className="h-4 w-4" /> Manage Subjects
          </Button>

          {showTimetable && (
            <Button 
              variant="outline"
              onClick={handleToggleSelectionMode}
              className={`font-bold flex items-center gap-2 border border-border shadow-2xs transition-all ${
                isSelectionMode 
                  ? 'bg-primary/10 text-text-primary border-primary/20 hover:bg-primary/20' 
                  : 'hover:bg-zinc-50'
              }`}
            >
              <Download className="h-4 w-4" /> {isSelectionMode ? 'Exit Download Mode' : 'Download Schedule'}
            </Button>
          )}
        </div>
      </div>

      {/* Error notification */}
      {error && (
        <div className="p-3 bg-red-500/10 border border-red-500/20 text-red-600 rounded-xl text-xs font-semibold">
          {error}
        </div>
      )}

      {!showTimetable ? (
        <div className="flex flex-col items-center justify-center min-h-[400px] w-full px-4 py-12 gap-6 animate-in fade-in duration-300">
          <div className="flex flex-col md:flex-row gap-6 w-full max-w-3xl justify-center items-stretch">
            {/* Card 1: Timetable Settings Required */}
            {!isTimetableConfigured && (
              <Card className="flex-1 max-w-md w-full shadow-lg border border-border bg-surface p-8 rounded-3xl flex flex-col justify-between text-center">
                <div>
                  <div className="mx-auto w-12 h-12 rounded-full bg-primary/10 flex items-center justify-center mb-4">
                    <Calendar className="h-6 w-6 text-text-primary" />
                  </div>
                  <h3 className="text-xl font-bold text-text-primary tracking-tight font-display">Timetable setup has not been completed yet.</h3>
                  <p className="text-xs text-text-secondary mt-3 leading-relaxed">
                    Configure your school timetable before creating daily schedules.
                  </p>
                </div>
                <div className="mt-6">
                  <Button onClick={() => navigate('/school-admin/audits-settings')} className="font-bold w-full py-2.5 shadow-sm bg-primary hover:bg-primary/95 text-white">
                    Configure Timetable
                  </Button>
                </div>
              </Card>
            )}

            {/* Card 2: Subjects Required */}
            {!hasSchoolSubjects && (
              <Card className="flex-1 max-w-md w-full shadow-lg border border-border bg-surface p-8 rounded-3xl flex flex-col justify-between text-center">
                <div>
                  <div className="mx-auto w-12 h-12 rounded-full bg-primary/10 flex items-center justify-center mb-4">
                    <Users className="h-6 w-6 text-text-primary" />
                  </div>
                  <h3 className="text-xl font-bold text-text-primary tracking-tight font-display">No subjects have been created yet.</h3>
                  <p className="text-xs text-text-secondary mt-3 leading-relaxed">
                    Create school subjects before assigning timetable periods.
                  </p>
                </div>
                <div className="mt-6">
                  <Button onClick={handleOpenSubjectModal} className="font-bold w-full py-2.5 shadow-sm bg-primary hover:bg-primary/95 text-white">
                    Manage Subjects
                  </Button>
                </div>
              </Card>
            )}
          </div>
        </div>
      ) : (
        <>
          {/* Control Panel Filter bar */}
          <div className="p-5 bg-zinc-50/50 dark:bg-zinc-900/50 border border-border rounded-2xl shadow-2xs flex flex-col md:flex-row md:items-center justify-between gap-6">
            <div className="flex flex-wrap items-center gap-4">
              <div className="flex flex-col gap-1">
                <span className="text-[11px] font-bold text-text-secondary uppercase">Class Selection</span>
                <CustomSelect
                  value={selectedClassId}
                  onChange={setSelectedClassId}
                  options={classes.map(c => ({
                    value: c.id,
                    label: `${getShortClassName(c.name)}${c.section ? ` - ${c.section}` : ''}`
                  }))}
                />
              </div>

              <div className="flex flex-col gap-1">
                <span className="text-[11px] font-bold text-text-secondary uppercase">Weekly Calendar Navigation</span>
                <div className="flex items-center gap-1">
                  <Button 
                    variant="outline" 
                    size="icon" 
                    onClick={handlePrevWeek} 
                    className="h-10 w-10 border border-border hover:bg-zinc-50"
                  >
                    <ChevronLeft className="h-4 w-4" />
                  </Button>
                  
                  <div className="relative">
                    <Input
                      type="date"
                      value={currentDate}
                      onChange={e => setCurrentDate(e.target.value)}
                      onClick={e => e.target.showPicker?.()}
                      className="h-10 px-4 rounded-full border border-border bg-surface text-xs font-bold text-text-primary focus:outline-none focus:ring-0 focus-visible:ring-0 focus:border-border-strong cursor-pointer"
                    />
                  </div>

                  <Button 
                    variant="outline" 
                    size="icon" 
                    onClick={handleNextWeek} 
                    className="h-10 w-10 border border-border hover:bg-zinc-50"
                  >
                    <ChevronRight className="h-4 w-4" />
                  </Button>
                </div>
              </div>
            </div>

            {/* Date range descriptor badge */}
            <div className="flex flex-col items-end gap-1">
              <span className="text-[11px] font-bold text-text-secondary uppercase">Active Range</span>
              <span className="text-sm font-bold text-text-primary font-sans">{getWeekRangeStr()}</span>
            </div>
          </div>

          {/* Week Locked Banner */}
          {isWeekLocked && (
            <div className="p-4 bg-zinc-100 border border-zinc-200 dark:bg-zinc-900/50 dark:border-zinc-800 rounded-2xl flex items-center justify-between">
              <div className="flex items-center gap-3">
                <div className="w-9 h-9 rounded-full bg-zinc-200 dark:bg-zinc-800 flex items-center justify-center">
                  <Lock className="h-4 w-4 text-zinc-600" />
                </div>
                <div>
                  <p className="text-xs font-bold text-text-primary font-display">Schedule Locked (Past Week)</p>
                  <p className="text-[11px] text-text-muted mt-0.5">{isReadOnly ? 'Timetable operations are read-only in archived years.' : 'Past dates are locked to preserve history. You cannot add, modify, or delete entries.'}</p>
                </div>
              </div>
              <span className="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase bg-zinc-200 text-zinc-600 border border-zinc-300">
                LOCKED
              </span>
            </div>
          )}

          {/* Six working day cards grid */}
          {(() => {
            const workingDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            const hasAnyDraftDays = workingDays.some(d => {
              const ps = timetableData[d]?.periods || [];
              return ps.length > 0 && ps.some(p => p.is_published !== 1 && p.is_published !== true);
            });
            return (
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            {workingDays.map(dayName => {
              const weekDates = getWeekDates(currentDate);
              const dayData = timetableData[dayName] || { date: '', periods: [] };
              const dateStr = dayData.date || weekDates[dayName] || '';
              const periodsList = dayData.periods || [];
              const isPublished = periodsList.length > 0 && periodsList.every(p => p.is_published === 1);
              const scheduledNums = periodsList.map(p => p.period_number);
              const availableConfig = periodConfigs.find(c => !scheduledNums.includes(c.period_number));
              const nextPeriodNum = availableConfig ? availableConfig.period_number : null;
              const isHoliday = dateStr && holidays.some(h => h.date === dateStr);
              const isDayLocked = isReadOnly || isWeekLocked || (dateStr && dateStr < getLocalDateStr()) || isHoliday;
              const isToday = dateStr === getLocalDateStr();

              return (
                <Card 
                  key={dayName} 
                  onClick={() => {
                    if (isSelectionMode) {
                      handleToggleDaySelection(dayName);
                    }
                  }}
                  className={`flex flex-col justify-between border-2 rounded-3xl p-6 transition-all duration-300 min-h-[460px] bg-surface-sunken ${
                    activeDropdownDay === dayName ? 'relative z-40' : 'relative z-0 focus-within:z-30 hover:z-20'
                  } ${
                    isSelectionMode ? 'cursor-pointer select-none' : ''
                  } ${
                    isToday 
                      ? 'border-primary/80 ring-2 ring-primary/10 shadow-md' 
                      : 'border-border'
                  } ${
                    isSelectionMode && selectedDays.includes(dayName)
                      ? 'ring-2 ring-primary border-primary bg-primary/5'
                      : ''
                  }`}
                >
                  <div className="space-y-4">
                    <div className="flex items-center justify-between pb-3 border-b border-border/80">
                      <div className="flex items-center gap-3">
                        {isSelectionMode && (
                          <button
                            type="button"
                            onClick={(e) => {
                              e.stopPropagation();
                              handleToggleDaySelection(dayName);
                            }}
                            className={`w-5 h-5 rounded-full flex items-center justify-center border transition-all ${
                              selectedDays.includes(dayName)
                                ? 'bg-primary border-primary text-white'
                                : 'border-zinc-300 dark:border-zinc-700 bg-surface text-transparent'
                            }`}
                          >
                            <div className="w-1.5 h-1.5 bg-current rounded-full" />
                          </button>
                        )}
                        <div>
                          <h3 className="text-xl font-bold text-text-primary tracking-tight font-display">{dayName}</h3>
                          <p className="text-[11px] text-text-muted font-bold mt-0.5">
                            {formatLocalDate(dateStr)}
                          </p>
                        </div>
                      </div>
                      <div className="flex items-center gap-2">
                        {periodsList.length > 0 && (
                          <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase tracking-wider border ${
                            isPublished 
                              ? 'bg-green-500/10 text-green-600 dark:text-green-400 border-green-500/20'
                              : 'bg-amber-500/10 text-amber-600 dark:text-amber-500 border-amber-500/20'
                          }`}>
                            {isPublished ? 'Published' : 'Draft'}
                          </span>
                        )}
                        {!isDayLocked && !isSelectionMode && (
                          <div className="flex-shrink-0">
                            <DropdownMenu>
                              <DropdownItem
                                disabled={!hasAnyDraftDays || actionLoading === 'publish-all'}
                                onClick={() => handlePublishAllDraftDays(dateStr)}
                              >
                                {actionLoading === 'publish-all' ? 'Publishing...' : 'Publish'}
                              </DropdownItem>
                              <DropdownItem 
                                disabled={periodsList.length === 0}
                                onClick={() => handleCopySchedule(dayName)}
                              >
                                Copy Schedule
                              </DropdownItem>
                              <DropdownItem 
                                disabled={!copiedSchedule || String(copiedSchedule.classId) !== String(selectedClassId)}
                                onClick={() => handleOpenPasteConfirm(dayName)}
                              >
                                Paste Schedule
                              </DropdownItem>
                              <DropdownItem 
                                destructive
                                disabled={periodsList.length === 0}
                                onClick={() => handleOpenDeleteDayConfirm(dayName)}
                              >
                                Delete Timetable
                              </DropdownItem>
                            </DropdownMenu>
                          </div>
                        )}
                      </div>
                    </div>

                    <div className={`space-y-2 overflow-y-auto pr-1 pb-1 ${
                      !isHoliday && !isDayLocked && !(loading || !dateStr) && !(periodsList.length < periodConfigs.length)
                        ? 'max-h-[360px]'
                        : 'max-h-[310px]'
                    }`}>
                      {periodsList.length === 0 ? (
                        <div className="py-12 text-center text-xs text-text-muted font-semibold">
                          No periods scheduled.
                        </div>
                      ) : (
                        periodsList.map((p) => {
                          const timingStr = getPeriodTimingStr(p.period_number);
                          const teacherText = p.is_backup ? (
                            <span className="text-text-primary font-bold">{p.backup_teacher_name}</span>
                          ) : (
                            <span className="text-text-primary font-bold">{p.teacher_name}</span>
                          );

                          return (
                            <div 
                              key={p.id} 
                              className="flex items-center justify-between py-2 px-3 bg-surface border border-border-strong rounded-xl relative transition-all group"
                            >
                              <div className="space-y-0.5 min-w-0 flex-1">
                                <h4 className="text-xs font-bold text-text-primary truncate">
                                  Period {p.period_number}: {p.subject_name}
                                  {p.is_backup && (
                                    <span className="text-amber-500 font-bold ml-1">(Backup)</span>
                                  )}
                                </h4>
                                {timingStr ? (
                                  <p className="text-[11px] text-text-secondary font-bold font-sans mt-0.5 truncate">
                                    {teacherText} | {timingStr}
                                  </p>
                                ) : (
                                  <p className="text-[11px] text-text-secondary font-bold mt-0.5 truncate">
                                    Taught by: {teacherText}
                                  </p>
                                )}
                              </div>
                              
                              {!isDayLocked && (
                                <div className="ml-2 flex-shrink-0">
                                  <DropdownMenu>
                                    <DropdownItem onClick={() => {
                                      setActiveTimetableItem(p);
                                      setActiveDate(dateStr);
                                      setIsReplaceModalOpen(true);
                                    }}>
                                      Replace Teacher
                                    </DropdownItem>
                                    <DropdownItem onClick={() => {
                                      setActiveTimetableItem(p);
                                      setActiveDate(dateStr);
                                      setIsBackupModalOpen(true);
                                    }}>
                                      Assign Backup
                                    </DropdownItem>
                                    <DropdownItem onClick={() => handleCopySchedule(dayName)}>
                                      Copy Schedule
                                    </DropdownItem>
                                    <DropdownItem 
                                      disabled={!copiedSchedule || String(copiedSchedule.classId) !== String(selectedClassId)}
                                      onClick={() => handleOpenPasteConfirm(dayName)}
                                    >
                                      Paste Schedule
                                    </DropdownItem>
                                    <DropdownItem destructive onClick={() => setPeriodToDelete({ id: p.id, date: dateStr })}>
                                      Remove
                                    </DropdownItem>
                                  </DropdownMenu>
                                </div>
                              )}
                            </div>
                          );
                        })
                      )}
                    </div>
                  </div>

                  {isHoliday ? (
                    <div className="flex items-center justify-center gap-1.5 py-3 mt-4 border-t border-border bg-zinc-500/5 text-zinc-500 text-xs font-bold font-sans rounded-b-2xl">
                      <Lock className="h-3.5 w-3.5" />
                      <span>School Holiday – Timetable cannot be created for this date.</span>
                    </div>
                  ) : isDayLocked ? (
                    <div className="flex items-center justify-center gap-1.5 py-3 mt-4 border-t border-border bg-zinc-500/5 text-zinc-500 text-xs font-bold font-sans rounded-b-2xl">
                      <Lock className="h-3.5 w-3.5" />
                      <span>Schedule locked (Past day)</span>
                    </div>
                  ) : loading || !dateStr ? (
                    <div className="h-9 w-full bg-zinc-100 dark:bg-zinc-850 rounded-xl animate-pulse mt-4"></div>
                  ) : periodsList.length < periodConfigs.length ? (
                    <div className="mt-4 pt-3 border-t border-border/80 space-y-2.5">
                        <div className="space-y-2">
                          <div className="grid grid-cols-2 gap-2">
                            <CustomSelect
                              value={addPeriodForm[dayName].subject_id}
                              onChange={val => {
                                setAddPeriodForm(p => ({
                                  ...p,
                                  [dayName]: { ...p[dayName], subject_id: val }
                                }));
                                setFormErrors(prev => ({
                                  ...prev,
                                  [dayName]: ''
                                }));
                              }}
                              onOpenChange={open => setActiveDropdownDay(open ? dayName : null)}
                              placeholder="Select Subject"
                              options={[
                                { value: '', label: 'Select Subject' },
                                ...subjects
                                  .filter(s => !periodsList.some(p => String(p.subject_id) === String(s.id)))
                                  .map(s => ({ value: s.id, label: s.name }))
                              ]}
                              className="w-full"
                              buttonClassName="w-full h-9 min-w-0 px-3 text-xs"
                            />

                            <CustomSelect
                              value={addPeriodForm[dayName].teacher_id}
                              onChange={val => {
                                setAddPeriodForm(p => ({
                                  ...p,
                                  [dayName]: { ...p[dayName], teacher_id: val }
                                }));
                                setFormErrors(prev => ({
                                  ...prev,
                                  [dayName]: ''
                                }));
                              }}
                              onOpenChange={open => setActiveDropdownDay(open ? dayName : null)}
                              placeholder="Select Teacher"
                              options={[
                                { value: '', label: 'Select Teacher' },
                                ...staff
                                  .filter(t => {
                                    const isTeacher = t.status === 'ACTIVE' && (
                                      t.role === 'Teacher' || 
                                      t.role === 'TEACHER' || 
                                      t.role === 'PRINCIPAL' || 
                                      t.is_principal == 1 || 
                                      t.is_principal === true || 
                                      t.is_principal === '1'
                                    );
                                    if (!isTeacher) return false;
                                    const isOccupiedInPeriod = allTimetableEntries.some(entry => {
                                      return entry.day_of_week === dayName &&
                                             entry.period_number === nextPeriodNum &&
                                             entry.active_teacher_id === t.id &&
                                             String(entry.class_id) !== String(selectedClassId);
                                    });
                                    if (isOccupiedInPeriod) return false;

                                    const dailyAssigned = t.day_workloads?.[dayName] ?? 0;
                                    const max = periodConfigs.length;
                                    return dailyAssigned < max;
                                  })
                                  .map(t => ({ value: t.id, label: t.name }))
                              ]}
                              className="w-full"
                              buttonClassName="w-full h-9 min-w-0 px-3 text-xs"
                            />
                          </div>

                          {formErrors[dayName] && (
                            <p className="text-[11px] text-red-500 font-bold leading-normal font-sans">
                              {formErrors[dayName]}
                            </p>
                          )}

                          <Button
                            onClick={() => handleAddPeriod(dayName)}
                            disabled={actionLoading === 'add-' + dayName}
                            className="w-full h-9 bg-primary hover:bg-primary/95 text-white font-bold rounded-lg shadow-sm transition-all flex items-center justify-center gap-1.5"
                          >
                            {actionLoading === 'add-' + dayName ? (
                              <>
                                <Loader2 className="h-4 w-4 animate-spin" /> Adding...
                              </>
                            ) : (
                              <>
                                <Plus className="h-4 w-4" /> Add Period
                              </>
                            )}
                          </Button>
                        </div>
                    </div>
                  ) : null}
                </Card>
              );
            })}
          </div>
            );
          })()}
        </>
      )}

      {/* Modal: Subject Management */}
      <Dialog
        isOpen={isSubjectModalOpen}
        onClose={() => {
          setIsSubjectModalOpen(false);
          setNewSubject({ id: '', name: '' });
          setSubjectError('');
        }}
        title="Subject Management"
        description="Create and delete subjects in the school catalog."
        className="w-[95vw] md:max-w-xl"
        footer={<Button variant="secondary" onClick={() => setIsSubjectModalOpen(false)}>Close</Button>}
      >
        <div className="space-y-6 pt-4">


          {/* Subject Add form */}
          <form
            onSubmit={(e) => {
              e.preventDefault();
              handleSaveSubject();
            }}
            className="p-4 border border-border bg-zinc-50/50 dark:bg-zinc-950/20 rounded-2xl space-y-4"
          >
            <h4 className="text-xs font-bold text-text-primary uppercase tracking-wide">
              {newSubject.id ? 'Edit Subject' : 'Add Subject'}
            </h4>
            {subjectError && (
              <div className="p-3 bg-red-500/10 border border-red-500/20 text-red-600 rounded-xl text-xs font-semibold">
                {subjectError}
              </div>
            )}
            <div className="flex flex-col sm:flex-row gap-3">
              <div className="flex-1 space-y-1.5">
                <label htmlFor="subject-name" className="text-[11px] font-bold text-text-secondary uppercase">
                  Subject Name * <span className="text-[10px] text-text-muted font-normal lowercase">(separate multiple with comma)</span>
                </label>
                <Input
                  ref={subjectInputRef}
                  id="subject-name"
                  placeholder="e.g. English, Hindi, Math..."
                  value={newSubject.name}
                  onChange={e => {
                    setNewSubject(p => ({ ...p, name: e.target.value }));
                    setSubjectError('');
                  }}
                  onKeyDown={e => {
                    if (e.key === 'Enter') {
                      e.preventDefault();
                      handleSaveSubject();
                    }
                  }}
                  className="h-10 text-xs font-semibold text-text-primary border border-border bg-surface rounded-full w-full outline-none focus:outline-none focus:ring-0 focus-visible:ring-0 focus:border-border focus-visible:border-border"
                />
              </div>
              <div className="sm:self-end">
                <Button type="submit" disabled={actionLoading === 'modal'} className="h-10 w-full font-bold rounded-full px-6 shadow-xs">
                  {actionLoading === 'modal' ? (newSubject.id ? 'Updating...' : 'Adding...') : (newSubject.id ? 'Update Subject' : 'Add Subject')}
                </Button>
              </div>
            </div>
          </form>

          {/* Subjects List */}
          <div className="space-y-3">
            <h4 className="text-xs font-bold text-text-primary uppercase tracking-wide">Active Subjects</h4>
            <div className="flex flex-wrap gap-2 pt-2 max-h-[30vh] overflow-y-auto pr-1">
              {modalSubjects.length === 0 ? (
                <p className="text-center text-text-muted text-xs py-4 w-full">No subjects found.</p>
              ) : (
                modalSubjects.map(s => (
                  <div 
                    key={s.id} 
                    className="flex items-center gap-2 px-3.5 py-1.5 bg-zinc-50/50 dark:bg-zinc-950/20 border border-border rounded-full text-xs font-bold text-text-primary hover:bg-zinc-100 dark:hover:bg-zinc-900 transition-colors animate-in zoom-in duration-200"
                  >
                    <span>{s.name}</span>
                    <button
                      type="button"
                      onClick={() => {
                        setSubjectToDelete(s);
                        setDeleteError('');
                        setIsDeleteConfirmOpen(true);
                      }}
                      className="text-red-500 hover:text-red-700 transition-colors font-bold ml-1 cursor-pointer"
                    >
                      ✕
                    </button>
                  </div>
                ))
              )}
            </div>
          </div>
        </div>
      </Dialog>

      {/* Modal: Paste Schedule Confirmation */}
      <Dialog
        isOpen={isPasteConfirmOpen}
        onClose={() => {
          setIsPasteConfirmOpen(false);
          setPasteDestinationDay('');
        }}
        title="Paste Schedule"
        description=""
        className="w-[95vw] md:max-w-md"
        footer={
          <div className="flex justify-end gap-3 w-full">
            <Button 
              variant="secondary" 
              onClick={() => {
                setIsPasteConfirmOpen(false);
                setPasteDestinationDay('');
              }}
            >
              Cancel
            </Button>
            <Button 
              onClick={handlePasteSchedule} 
              disabled={actionLoading === 'paste'}
              className="bg-primary hover:bg-primary-hover text-primary-fg font-bold"
            >
              {actionLoading === 'paste' ? 'Pasting...' : 'Paste Schedule'}
            </Button>
          </div>
        }
      >
        <div className="space-y-4 pt-4">
          {(timetableData[pasteDestinationDay]?.periods || []).length > 0 ? (
            <p className="text-xs text-text-secondary leading-relaxed">
              This action will replace all existing periods for <strong className="text-text-primary">{pasteDestinationDay}</strong> with the copied schedule from <strong className="text-text-primary">{copiedSchedule?.dayName}</strong>.
            </p>
          ) : (
            <p className="text-xs text-text-secondary leading-relaxed">
              This will replace the existing timetable for <strong className="text-text-primary">{pasteDestinationDay}</strong> with the copied schedule from <strong className="text-text-primary">{copiedSchedule?.dayName}</strong>.
            </p>
          )}
          <p className="text-xs text-text-secondary leading-relaxed">
            Do you want to continue?
          </p>
        </div>
      </Dialog>

      {/* Modal: Delete Day Timetable Confirmation */}
      <Dialog
        isOpen={isDeleteDayConfirmOpen}
        onClose={() => {
          setIsDeleteDayConfirmOpen(false);
          setDayToDelete('');
        }}
        title="Delete Timetable?"
        description=""
        className="w-[95vw] md:max-w-md"
        footer={
          <div className="flex justify-end gap-3 w-full">
            <Button 
              variant="secondary" 
              onClick={() => {
                setIsDeleteDayConfirmOpen(false);
                setDayToDelete('');
              }}
            >
              Cancel
            </Button>
            <Button 
              variant="destructive" 
              onClick={handleDeleteDayTimetable} 
              disabled={Boolean(actionLoading && typeof actionLoading === 'string' && actionLoading.startsWith('delete-day'))}
            >
              {actionLoading && typeof actionLoading === 'string' && actionLoading.startsWith('delete-day') ? 'Deleting...' : 'Delete Timetable'}
            </Button>
          </div>
        }
      >
        <div className="space-y-3 pt-2">
          <p className="text-xs text-text-secondary leading-relaxed">
            Are you sure you want to delete all scheduled periods for <strong className="text-text-primary">{dayToDelete}</strong>?
          </p>
          <p className="text-xs text-text-muted leading-relaxed">
            This action will remove all periods scheduled for this day. Teachers assigned to these periods will become available for new assignments.
          </p>
        </div>
      </Dialog>

      {/* Modal: Subject Delete Confirmation */}
      <Dialog
        isOpen={isDeleteConfirmOpen}
        onClose={() => {
          setIsDeleteConfirmOpen(false);
          setSubjectToDelete(null);
          setDeleteError('');
        }}
        title="Remove Subject?"
        description=""
        className="w-[95vw] md:max-w-md"
        footer={
          <div className="flex justify-end gap-3 w-full">
            <Button 
              variant="secondary" 
              onClick={() => {
                setIsDeleteConfirmOpen(false);
                setSubjectToDelete(null);
                setDeleteError('');
              }}
            >
              Cancel
            </Button>
            <Button 
              variant="destructive" 
              onClick={handleDeleteSubject} 
              disabled={actionLoading === 'modal'}
              className="bg-red-600 hover:bg-red-700 text-white font-bold"
            >
              {actionLoading === 'modal' ? 'Removing...' : 'Remove Subject'}
            </Button>
          </div>
        }
      >
        <div className="space-y-4 pt-4">
          {deleteError && (
            <div className="p-3 bg-red-500/10 border border-red-500/20 text-red-600 rounded-xl text-xs font-semibold leading-relaxed">
              {deleteError}
            </div>
          )}
          <p className="text-xs text-text-secondary leading-relaxed">
            Are you sure you want to remove <strong className="text-text-primary">"{subjectToDelete?.name}"</strong>? <br />
            This action cannot be undone and any future timetable assignments using this subject may be affected.
          </p>
        </div>
      </Dialog>

      {/* Modal: Assign Backup Teacher */}
      <Dialog
        isOpen={isBackupModalOpen}
        onClose={() => setIsBackupModalOpen(false)}
        title="Assign Backup Teacher"
        description={`Temporarily assign a backup teacher for Period ${activeTimetableItem?.period_number} on ${formatLocalDate(activeDate)} only.`}
        contentClassName="overflow-visible min-h-[280px] pb-32"
        footer={<>
          <Button variant="secondary" onClick={() => setIsBackupModalOpen(false)}>Cancel</Button>
          <Button onClick={handleAssignBackup} disabled={actionLoading === 'modal'}>Assign Backup</Button>
        </>}
      >
        <div className="space-y-4 pt-2 min-h-[220px] pb-24">
          <div className="space-y-1.5">
            <label className="text-xs font-bold text-text-secondary uppercase">Select Backup Teacher</label>
            <CustomSelect
              value={backupTeacherId}
              onChange={val => setBackupTeacherId(val)}
              placeholder="Select Backup Teacher"
              options={[
                { value: '', label: 'Select Backup Teacher' },
                ...staff
                  .filter(t => {
                    const isTeacher = t.status === 'ACTIVE' && (
                      t.role === 'Teacher' || 
                      t.role === 'TEACHER' || 
                      t.role === 'PRINCIPAL' || 
                      t.is_principal == 1 || 
                      t.is_principal === true || 
                      t.is_principal === '1'
                    );
                    if (!isTeacher || t.id === activeTimetableItem?.teacher_id) return false;
                    const dayName = activeTimetableItem?.day_of_week;
                    const periodNum = activeTimetableItem?.period_number;
                    const isOccupiedInPeriod = allTimetableEntries.some(entry => {
                      return entry.day_of_week === dayName &&
                             entry.period_number === periodNum &&
                             entry.active_teacher_id === t.id &&
                             String(entry.class_id) !== String(selectedClassId);
                    });
                    if (isOccupiedInPeriod) return false;

                    const dailyAssigned = t.day_workloads?.[dayName] ?? 0;
                    const max = periodConfigs.length;
                    return dailyAssigned < max;
                  })
                  .map(t => ({ value: t.id, label: t.name }))
              ]}
              className="w-full"
              buttonClassName="w-full h-10 min-w-0 px-4 text-xs font-semibold"
            />
            <p className="text-[11px] text-text-muted mt-1">Note: This assignment will automatically expire. The main teacher returns on the next recurring date.</p>
          </div>
        </div>
      </Dialog>

      {/* Modal: Replace Teacher */}
      <Dialog
        isOpen={isReplaceModalOpen}
        onClose={() => setIsReplaceModalOpen(false)}
        title="Replace Teacher Permanently"
        description={`Permanently replace the teacher for Period ${activeTimetableItem?.period_number} on all future recurring ${activeTimetableItem?.day_of_week}s.`}
        contentClassName="overflow-visible min-h-[280px] pb-32"
        footer={<>
          <Button variant="secondary" onClick={() => setIsReplaceModalOpen(false)}>Cancel</Button>
          <Button onClick={handleReplaceTeacher} disabled={actionLoading === 'modal'}>Replace permanently</Button>
        </>}
      >
        <div className="space-y-4 pt-2 min-h-[220px] pb-24">
          <div className="space-y-1.5">
            <label className="text-xs font-bold text-text-secondary uppercase">Select Replacement Teacher</label>
            <CustomSelect
              value={replaceTeacherId}
              onChange={val => setReplaceTeacherId(val)}
              placeholder="Select Replacement Teacher"
              options={[
                { value: '', label: 'Select Replacement Teacher' },
                ...staff
                  .filter(t => {
                    const isTeacher = t.status === 'ACTIVE' && (
                      t.role === 'Teacher' || 
                      t.role === 'TEACHER' || 
                      t.role === 'PRINCIPAL' || 
                      t.is_principal == 1 || 
                      t.is_principal === true || 
                      t.is_principal === '1'
                    );
                    if (!isTeacher || t.id === activeTimetableItem?.teacher_id) return false;
                    const dayName = activeTimetableItem?.day_of_week;
                    const periodNum = activeTimetableItem?.period_number;
                    const isOccupiedInPeriod = allTimetableEntries.some(entry => {
                      return entry.day_of_week === dayName &&
                             entry.period_number === periodNum &&
                             entry.active_teacher_id === t.id &&
                             String(entry.class_id) !== String(selectedClassId);
                    });
                    if (isOccupiedInPeriod) return false;

                    const dailyAssigned = t.day_workloads?.[dayName] ?? 0;
                    const max = periodConfigs.length;
                    return dailyAssigned < max;
                  })
                  .map(t => ({ value: t.id, label: t.name }))
              ]}
              className="w-full"
              buttonClassName="w-full h-10 min-w-0 px-4 text-xs font-semibold"
            />
            <p className="text-[11px] text-text-muted mt-1">Warning: This update applies to all future weeks. History remains locked and unchanged.</p>
          </div>
        </div>
      </Dialog>

      {/* Modal: Confirm Delete Period */}
      <Dialog
        isOpen={!!periodToDelete}
        onClose={() => setPeriodToDelete(null)}
        title="Remove Period Assignment"
        description="Are you sure you want to remove this period assignment?"
        footer={<>
          <Button variant="secondary" onClick={() => setPeriodToDelete(null)}>Cancel</Button>
          <Button variant="destructive" onClick={async () => {
            if (periodToDelete) {
              await handleDeletePeriod(periodToDelete.id, periodToDelete.date);
              setPeriodToDelete(null);
            }
          }} disabled={actionLoading === 'modal'}>
            Remove Period
          </Button>
        </>}
      >
        <div className="space-y-4 pt-4">
          <p className="text-xs text-text-secondary leading-relaxed">
            This action will permanently delete this period from the master recurring weekly schedule.
          </p>
        </div>
      </Dialog>

      {/* Floating Action Bar in Selection Mode */}
      {isSelectionMode && selectedDays.length > 0 && (
        <div className="fixed bottom-6 left-1/2 transform -translate-x-1/2 bg-surface border border-border rounded-full px-6 py-3 shadow-xl flex items-center gap-4 z-50 animate-in fade-in slide-in-from-bottom duration-300">
          <span className="text-xs font-bold text-text-secondary">{selectedDays.length} day(s) selected</span>
          <div className="h-4 w-px bg-border" />
          <Button 
            onClick={handleDownloadPDF}
            className="font-bold flex items-center gap-1.5 px-4 h-9 bg-primary hover:bg-primary-hover text-primary-fg rounded-full shadow-md"
          >
            <Download className="h-3.5 w-3.5" /> Download PDF
          </Button>
          <Button 
            onClick={handlePrintSchedule}
            className="font-bold flex items-center gap-1.5 px-4 h-9 bg-zinc-900 hover:bg-zinc-800 text-white rounded-full shadow-md"
          >
            <Printer className="h-3.5 w-3.5" /> Print
          </Button>
        </div>
      )}

      {/* Off-screen Printable Template */}
      <div style={{ position: 'absolute', left: '-9999px', top: '-9999px' }}>
        <div id="timetable-print-area" className="p-8 bg-white text-black font-sans space-y-8" style={{ width: '175mm' }}>
          <div className="border-b-2 border-black pb-4 text-center">
            <h1 className="text-2xl font-bold uppercase tracking-wider">Academic Timetable Schedule</h1>
            {selectedClassId && (() => {
              const cls = classes.find(c => String(c.id) === String(selectedClassId));
              if (!cls) return null;
              return <p className="text-sm font-bold mt-1">Class: {cls.name}{cls.section ? ` - ${cls.section}` : ''}</p>;
            })()}
          </div>
          {(() => {
            const selectedDaysList = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
              .filter(dayName => selectedDays.includes(dayName));

            if (selectedDaysList.length === 0) return null;

            const getDayComparisonKey = (dayName) => {
              const periods = timetableData[dayName]?.periods || [];
              return periods.map(p => 
                `${p.period_number}-${p.subject_id}-${p.teacher_id}-${p.is_backup || 0}-${p.backup_teacher_id || 0}`
              ).join('|');
            };

            const areIdentical = selectedDaysList.length <= 1 || 
              selectedDaysList.every(day => getDayComparisonKey(day) === getDayComparisonKey(selectedDaysList[0]));

            const renderDayContent = (dayName, showHeading) => {
              const dayData = timetableData[dayName] || { date: '', periods: [] };
              const periodsList = dayData.periods || [];

              return (
                <div key={dayName} className="border border-zinc-300 rounded-lg p-6 space-y-4 page-break-inside-avoid" style={{ pageBreakInside: 'avoid', breakInside: 'avoid' }}>
                  {showHeading && (
                    <div className="flex items-center justify-between border-b border-zinc-200 pb-2">
                      <h2 className="text-lg font-bold text-zinc-900">{dayName}</h2>
                    </div>
                  )}

                  {periodsList.length === 0 ? (
                    <p className="text-xs text-zinc-500 italic py-2">No periods assigned for this day.</p>
                  ) : (() => {
                    const renderList = [];
                    let breakRendered = false;
                    const afterNum = timetableSettings ? parseInt(timetableSettings.interval_after_period, 10) : 0;
                    const hasInterval = afterNum > 0 && timetableSettings && parseInt(timetableSettings.interval_duration, 10) > 0;

                    periodsList.forEach((p) => {
                      renderList.push({ type: 'period', data: p });
                      if (hasInterval && p.period_number === afterNum) {
                        renderList.push({ type: 'interval' });
                        breakRendered = true;
                      }
                    });

                    if (hasInterval && !breakRendered) {
                      const insertIdx = renderList.findIndex(item => item.type === 'period' && item.data.period_number > afterNum);
                      if (insertIdx !== -1) {
                        renderList.splice(insertIdx, 0, { type: 'interval' });
                      }
                    }

                    return (
                      <div className="space-y-3">
                        {renderList.map((item, idx) => {
                          if (item.type === 'interval') {
                            return (
                              <div key={`interval-${idx}`} className="text-center py-3 border-y border-dashed border-zinc-300 my-3 font-sans" style={{ pageBreakInside: 'avoid', breakInside: 'avoid' }}>
                                <p className="text-[11px] font-bold text-zinc-900 uppercase tracking-widest">INTERVAL BREAK</p>
                                {getIntervalTimingStr() && (
                                  <p className="text-xs font-bold text-zinc-600 mt-1">{getIntervalTimingStr()}</p>
                                )}
                              </div>
                            );
                          }

                          const p = item.data;
                          const timingStr = getPeriodTimingStr(p.period_number);
                          const teacherText = p.is_backup ? (
                            <span>
                              {p.backup_teacher_name} <span className="text-[11px] font-bold text-amber-600 bg-amber-50 border border-amber-200 px-1.5 py-0.2 rounded ml-1">Backup</span>
                            </span>
                          ) : (
                            p.teacher_name
                          );

                          return (
                            <div key={p.id} className="flex items-center justify-between text-xs py-2.5 border-b border-zinc-100 last:border-0" style={{ pageBreakInside: 'avoid', breakInside: 'avoid' }}>
                              <div className="space-y-0.5">
                                <p className="font-bold text-zinc-900">Period {p.period_number}: {p.subject_name}</p>
                                <p className="text-zinc-600">Teacher: {teacherText}</p>
                              </div>
                              {timingStr && (
                                <div className="text-right flex flex-col items-end flex-shrink-0 ml-4 w-36">
                                  <span className="text-[11px] font-bold text-zinc-500 uppercase tracking-wider bg-zinc-100 px-1.5 py-0.5 rounded border border-zinc-200">
                                    Time
                                  </span>
                                  <span className="text-[11px] font-bold text-zinc-900 mt-1 font-sans whitespace-nowrap">
                                    {timingStr}
                                  </span>
                                </div>
                              )}
                            </div>
                          );
                        })}
                      </div>
                    );
                  })()}
                </div>
              );
            };

            if (areIdentical) {
              return renderDayContent(selectedDaysList[0], false);
            } else {
              return (
                <div className="space-y-6">
                  {selectedDaysList.map(dayName => renderDayContent(dayName, true))}
                </div>
              );
            }
          })()}
        </div>
      </div>

    </div>
  );
}
