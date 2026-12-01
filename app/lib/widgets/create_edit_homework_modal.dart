import 'dart:async';
import 'dart:io';
import 'dart:math' as math;
import 'package:flutter/material.dart';
import 'package:file_picker/file_picker.dart';
import 'package:school_hub/services/http_service.dart' as http;
import '../services/homework_service.dart';
import '../utils/class_formatter.dart';

class DownwardDropdownOption<T> {
  final T value;
  final String label;
  final bool isSelected;

  const DownwardDropdownOption({
    required this.value,
    required this.label,
    this.isSelected = false,
  });
}

class _DownwardDropdownRoute<T> extends PopupRoute<T> {
  final LayerLink link;
  final double width;
  final double maxHeight;
  final Alignment targetAnchor;
  final Alignment followerAnchor;
  final Offset offset;
  final List<DownwardDropdownOption<T>> options;

  _DownwardDropdownRoute({
    required this.link,
    required this.width,
    required this.maxHeight,
    required this.targetAnchor,
    required this.followerAnchor,
    required this.offset,
    required this.options,
  });

  @override
  bool get barrierDismissible => true;

  @override
  Color get barrierColor => Colors.transparent;

  @override
  String get barrierLabel => 'Dismiss';

  @override
  Duration get transitionDuration => const Duration(milliseconds: 160);

  @override
  Widget buildPage(
    BuildContext context,
    Animation<double> animation,
    Animation<double> secondaryAnimation,
  ) {
    return Align(
      alignment: Alignment.topLeft,
      child: CompositedTransformFollower(
        link: link,
        showWhenUnlinked: false,
        targetAnchor: targetAnchor,
        followerAnchor: followerAnchor,
        offset: offset,
        child: FadeTransition(
          opacity: CurvedAnimation(parent: animation, curve: Curves.easeOut),
          child: Material(
            color: Colors.white,
            elevation: 8,
            shadowColor: Colors.black.withValues(alpha: 0.18),
            borderRadius: BorderRadius.circular(14),
            clipBehavior: Clip.antiAlias,
            child: Container(
              width: width,
              constraints: BoxConstraints(maxHeight: maxHeight),
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(14),
                border: Border.all(color: const Color(0xFFE2E8F0)),
              ),
              child: SingleChildScrollView(
                padding: const EdgeInsets.symmetric(vertical: 6, horizontal: 6),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: options.map((opt) {
                    return InkWell(
                      borderRadius: BorderRadius.circular(10),
                      onTap: () => Navigator.of(context).pop(opt.value),
                      child: Container(
                        width: double.infinity,
                        decoration: BoxDecoration(
                          color: opt.isSelected ? const Color(0xFFFEF3C7) : Colors.transparent,
                          borderRadius: BorderRadius.circular(10),
                        ),
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 10),
                        child: Row(
                          children: [
                            Expanded(
                              child: Text(
                                opt.label,
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: TextStyle(
                                  fontSize: 13,
                                  fontWeight: opt.isSelected ? FontWeight.w800 : FontWeight.w600,
                                  color: opt.isSelected
                                      ? const Color(0xFFB45309)
                                      : const Color(0xFF0F172A),
                                ),
                              ),
                            ),
                            if (opt.isSelected)
                              const Padding(
                                padding: EdgeInsets.only(left: 6),
                                child: Icon(
                                  Icons.check_rounded,
                                  size: 16,
                                  color: Color(0xFFD97706),
                                ),
                              ),
                          ],
                        ),
                      ),
                    );
                  }).toList(),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

Future<T?> showDownwardDropdownMenu<T>({
  required BuildContext context,
  required LayerLink link,
  required double width,
  double maxHeight = 220,
  Alignment targetAnchor = Alignment.bottomLeft,
  Alignment followerAnchor = Alignment.topLeft,
  Offset offset = const Offset(0, 6),
  required List<DownwardDropdownOption<T>> options,
}) {
  return Navigator.of(context).push<T>(
    _DownwardDropdownRoute<T>(
      link: link,
      width: width,
      maxHeight: maxHeight,
      targetAnchor: targetAnchor,
      followerAnchor: followerAnchor,
      offset: offset,
      options: options,
    ),
  );
}

class CreateEditHomeworkModal extends StatefulWidget {
  final HomeworkService homeworkService;
  final Map<String, dynamic>? initialHomework; // null for Create, object for Edit
  final int? initialClassId;

  const CreateEditHomeworkModal({
    Key? key,
    required this.homeworkService,
    this.initialHomework,
    this.initialClassId,
  }) : super(key: key);

  static Future<bool?> show(
    BuildContext context, {
    required HomeworkService homeworkService,
    Map<String, dynamic>? initialHomework,
    int? initialClassId,
  }) {
    return showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (context) => CreateEditHomeworkModal(
        homeworkService: homeworkService,
        initialHomework: initialHomework,
        initialClassId: initialClassId,
      ),
    );
  }

  @override
  State<CreateEditHomeworkModal> createState() => _CreateEditHomeworkModalState();
}

class _CreateEditHomeworkModalState extends State<CreateEditHomeworkModal> {
  final TextEditingController _descController = TextEditingController();
  final LayerLink _subjectLayerLink = LayerLink();
  final LayerLink _classLayerLink = LayerLink();
  final GlobalKey _subjectTriggerKey = GlobalKey();
  final GlobalKey _classTriggerKey = GlobalKey();

  List<dynamic> _classesList = [];
  int? _selectedClassId;

  List<Map<String, dynamic>> _subjectsList = [];
  int? _selectedSubjectId;
  String? _selectedSubjectName;

  bool _isLoadingDropdowns = false;

  List<Map<String, dynamic>> _attachments = [];
  bool _isUploading = false;
  bool _isSubmitting = false;
  String? _uploadStatusText;

  @override
  void initState() {
    super.initState();
    if (widget.initialHomework != null) {
      final initTitle = (widget.initialHomework!['title'] ?? '').toString().trim();
      _selectedSubjectName = initTitle.isNotEmpty ? initTitle : null;
      _selectedSubjectId = widget.initialHomework!['subject_id'] is int
          ? widget.initialHomework!['subject_id']
          : int.tryParse(widget.initialHomework!['subject_id']?.toString() ?? '');
      _descController.text = widget.initialHomework!['description'] ?? '';
      _selectedClassId = widget.initialHomework!['class_id'] is int
          ? widget.initialHomework!['class_id']
          : int.tryParse(widget.initialHomework!['class_id']?.toString() ?? '');
      if (widget.initialHomework!['attachments'] is List) {
        _attachments = List<Map<String, dynamic>>.from(
          (widget.initialHomework!['attachments'] as List).map((e) => Map<String, dynamic>.from(e)),
        );
      }
    } else if (widget.initialClassId != null) {
      _selectedClassId = widget.initialClassId;
    }
    _fetchInitialDropdownData();
  }

  @override
  void dispose() {
    _descController.dispose();
    super.dispose();
  }

  Future<void> _fetchInitialDropdownData() async {
    setState(() {
      _isLoadingDropdowns = true;
    });

    try {
      final results = await Future.wait([
        widget.homeworkService.fetchTeacherClasses().catchError((_) => <dynamic>[]),
        widget.homeworkService.fetchSubjects().catchError((_) => <dynamic>[]),
      ]);

      final classesRaw = results[0];
      final subjectsRaw = results[1];

      final sortedClasses = sortClassesAscending(classesRaw);

      final Map<String, Map<String, dynamic>> uniqueSubjectsMap = {};
      for (final item in subjectsRaw) {
        if (item is! Map) continue;
        final name = (item['name'] ?? '').toString().trim();
        if (name.isEmpty) continue;
        final key = name.toLowerCase();
        if (!uniqueSubjectsMap.containsKey(key)) {
          uniqueSubjectsMap[key] = {
            'id': item['id'] is int ? item['id'] : int.tryParse(item['id']?.toString() ?? ''),
            'name': name,
          };
        }
      }

      final List<Map<String, dynamic>> normalizedSubjects = uniqueSubjectsMap.values.toList()
        ..sort((a, b) => (a['name'] as String).toLowerCase().compareTo((b['name'] as String).toLowerCase()));

      // Match existing subject on Edit, or preserve legacy custom title if absent from school subjects
      int? resolvedSubjectId = _selectedSubjectId;
      String? resolvedSubjectName = _selectedSubjectName;
      if (widget.initialHomework != null) {
        Map<String, dynamic>? matched;
        if (resolvedSubjectId != null) {
          for (final s in normalizedSubjects) {
            if (s['id'] == resolvedSubjectId) {
              matched = s;
              break;
            }
          }
        }
        if (matched == null && resolvedSubjectName != null && resolvedSubjectName.isNotEmpty) {
          final targetLower = resolvedSubjectName.toLowerCase();
          for (final s in normalizedSubjects) {
            if ((s['name'] as String).toLowerCase() == targetLower) {
              matched = s;
              break;
            }
          }
        }
        if (matched != null) {
          resolvedSubjectId = matched['id'] as int?;
          resolvedSubjectName = matched['name'] as String?;
        } else if (resolvedSubjectName != null && resolvedSubjectName.isNotEmpty) {
          normalizedSubjects.insert(0, {
            'id': resolvedSubjectId,
            'name': resolvedSubjectName,
          });
        }
      }

      if (mounted) {
        setState(() {
          _classesList = sortedClasses;
          if (_selectedClassId == null && _classesList.isNotEmpty) {
            final first = _classesList.first;
            _selectedClassId = first['id'] is int ? first['id'] : int.tryParse(first['id'].toString());
          }
          _subjectsList = normalizedSubjects;
          _selectedSubjectId = resolvedSubjectId;
          _selectedSubjectName = resolvedSubjectName;
          _isLoadingDropdowns = false;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _isLoadingDropdowns = false;
        });
      }
    }
  }

  Future<void> _pickAndUploadAttachment() async {
    try {
      final result = await FilePicker.platform.pickFiles(
        type: FileType.custom,
        allowedExtensions: ['pdf', 'jpg', 'jpeg', 'png', 'webp'],
        allowMultiple: false,
      );

      if (result == null || result.files.isEmpty) return;

      final file = result.files.first;
      if (file.path == null) return;

      final ioFile = File(file.path!);
      final ext = file.extension?.toLowerCase() ?? '';
      final allowed = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

      if (!allowed.contains(ext)) {
        _showErrorSnackBar('Unsupported file format.');
        return;
      }

      if (file.size > 10 * 1024 * 1024) {
        _showErrorSnackBar('File size exceeds the allowed limit.');
        return;
      }

      setState(() {
        _isUploading = true;
        _uploadStatusText = 'Uploading attachment...';
      });

      final uploadedData = await widget.homeworkService.uploadAttachment(ioFile);

      if (mounted) {
        setState(() {
          _attachments.add(uploadedData);
          _isUploading = false;
          _uploadStatusText = null;
        });
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Attachment uploaded successfully.'),
            behavior: SnackBarBehavior.floating,
            backgroundColor: Colors.green,
            duration: Duration(seconds: 2),
          ),
        );
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _isUploading = false;
          _uploadStatusText = null;
        });
        _showErrorSnackBar(http.formatErrorMessage(
          e,
          fallback: 'Unable to upload attachment. Please try again.',
        ));
      }
    }
  }

  void _removeAttachment(int index) {
    setState(() {
      _attachments.removeAt(index);
    });
  }

  void _showErrorSnackBar(String message) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(message),
        behavior: SnackBarBehavior.floating,
        backgroundColor: Colors.red.shade700,
        duration: const Duration(seconds: 3),
      ),
    );
  }

  Future<void> _handleSubmit() async {
    final subjectTitle = (_selectedSubjectName ?? '').trim();
    final description = _descController.text.trim();

    if (_subjectsList.isNotEmpty && subjectTitle.isEmpty) {
      _showErrorSnackBar('Please select a subject.');
      return;
    }

    if (_selectedClassId == null) {
      _showErrorSnackBar('Please select a target class.');
      return;
    }

    if (description.isEmpty && _attachments.isEmpty) {
      _showErrorSnackBar('Please enter a homework description or upload at least one attachment.');
      return;
    }

    setState(() {
      _isSubmitting = true;
    });

    try {
      if (widget.initialHomework == null) {
        // Create
        await widget.homeworkService.createHomework(
          title: subjectTitle,
          subjectId: _selectedSubjectId,
          description: description,
          classId: _selectedClassId,
          attachments: _attachments,
        );
      } else {
        // Update
        final id = widget.initialHomework!['id'];
        await widget.homeworkService.updateHomework(
          id,
          title: subjectTitle,
          subjectId: _selectedSubjectId,
          description: description,
          classId: _selectedClassId,
          attachments: _attachments,
        );
      }

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              widget.initialHomework == null
                  ? 'Homework uploaded successfully.'
                  : 'Homework updated successfully.',
            ),
            behavior: SnackBarBehavior.floating,
            backgroundColor: Colors.green,
            duration: const Duration(seconds: 2),
          ),
        );
        Navigator.pop(context, true);
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _isSubmitting = false;
        });
        _showErrorSnackBar(http.formatErrorMessage(
          e,
          fallback: 'Failed to save homework',
        ));
      }
    }
  }

  Future<double?> _prepareTriggerForDownwardDropdown(GlobalKey triggerKey) async {
    if (FocusScope.of(context).hasFocus || MediaQuery.of(context).viewInsets.bottom > 0) {
      FocusScope.of(context).unfocus();
      await Future.delayed(const Duration(milliseconds: 140));
    }
    if (!mounted) return null;
    final renderBox = triggerKey.currentContext?.findRenderObject() as RenderBox?;
    if (renderBox == null) return null;
    return renderBox.size.width;
  }

  double _computeDownwardMaxHeight(GlobalKey triggerKey) {
    final renderBox = triggerKey.currentContext?.findRenderObject() as RenderBox?;
    if (renderBox == null) return 220.0;
    final offset = renderBox.localToGlobal(Offset.zero);
    final screenHeight = MediaQuery.of(context).size.height;
    final bottomSafe = MediaQuery.of(context).viewPadding.bottom;
    final availableBelow = screenHeight - bottomSafe - (offset.dy + renderBox.size.height + 6) - 12;
    if (availableBelow < 120) return 220.0;
    return math.min(230.0, availableBelow);
  }

  Future<void> _openSubjectDropdown() async {
    final width = await _prepareTriggerForDownwardDropdown(_subjectTriggerKey);
    if (!mounted || width == null || _subjectsList.isEmpty) return;

    final maxHeight = _computeDownwardMaxHeight(_subjectTriggerKey);
    final options = List<DownwardDropdownOption<int>>.generate(_subjectsList.length, (i) {
      final s = _subjectsList[i];
      final name = (s['name'] ?? '').toString().trim();
      final sid = s['id'] as int?;
      final isSelected = (sid != null && _selectedSubjectId != null && sid == _selectedSubjectId) ||
          (_selectedSubjectName != null && name.toLowerCase() == _selectedSubjectName!.toLowerCase());
      return DownwardDropdownOption<int>(
        value: i,
        label: name,
        isSelected: isSelected,
      );
    });

    final selectedIndex = await showDownwardDropdownMenu<int>(
      context: context,
      link: _subjectLayerLink,
      width: width,
      maxHeight: maxHeight,
      options: options,
    );

    if (selectedIndex != null && selectedIndex >= 0 && selectedIndex < _subjectsList.length) {
      final chosen = _subjectsList[selectedIndex];
      setState(() {
        _selectedSubjectId = chosen['id'] as int?;
        _selectedSubjectName = (chosen['name'] ?? '').toString().trim();
      });
    }
  }

  Future<void> _openClassDropdown() async {
    final width = await _prepareTriggerForDownwardDropdown(_classTriggerKey);
    if (!mounted || width == null || _classesList.isEmpty) return;

    final maxHeight = _computeDownwardMaxHeight(_classTriggerKey);
    final options = _classesList.map((c) {
      final int id = c['id'] is int ? c['id'] : int.parse(c['id'].toString());
      final String rawName = c['name']?.toString() ?? '';
      final String sec = c['section']?.toString() ?? '';
      final String label = formatShortClassName(rawName, section: sec);
      return DownwardDropdownOption<int>(
        value: id,
        label: label,
        isSelected: id == _selectedClassId,
      );
    }).toList();

    final selectedId = await showDownwardDropdownMenu<int>(
      context: context,
      link: _classLayerLink,
      width: width,
      maxHeight: maxHeight,
      options: options,
    );

    if (selectedId != null && selectedId != _selectedClassId) {
      setState(() {
        _selectedClassId = selectedId;
      });
    }
  }

  Widget _buildDropdownField({
    required GlobalKey triggerKey,
    required LayerLink link,
    required IconData icon,
    required Color iconColor,
    required String label,
    required bool isPlaceholder,
    required bool isLoading,
    required VoidCallback? onTap,
  }) {
    return CompositedTransformTarget(
      link: link,
      child: InkWell(
        key: triggerKey,
        onTap: onTap,
        borderRadius: BorderRadius.circular(12),
        child: Container(
          height: 46,
          padding: const EdgeInsets.symmetric(horizontal: 12),
          decoration: BoxDecoration(
            color: const Color(0xFFF8FAFC),
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: const Color(0xFFCBD5E1), width: 1.2),
          ),
          child: Row(
            children: [
              Icon(icon, size: 18, color: iconColor),
              const SizedBox(width: 8),
              Expanded(
                child: isLoading
                    ? const Align(
                        alignment: Alignment.centerLeft,
                        child: SizedBox(
                          width: 16,
                          height: 16,
                          child: CircularProgressIndicator(strokeWidth: 2, color: Color(0xFFC26600)),
                        ),
                      )
                    : Text(
                        label,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(
                          fontSize: 13,
                          fontWeight: isPlaceholder ? FontWeight.w600 : FontWeight.w700,
                          color: isPlaceholder ? const Color(0xFF64748B) : const Color(0xFF0F172A),
                        ),
                      ),
              ),
              const SizedBox(width: 4),
              const Icon(
                Icons.keyboard_arrow_down_rounded,
                size: 20,
                color: Color(0xFF475569),
              ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final isEdit = widget.initialHomework != null;
    final bottomPadding = MediaQuery.of(context).viewInsets.bottom;

    String currentClassLabel = 'Select Class';
    for (final c in _classesList) {
      final int id = c['id'] is int ? c['id'] : int.parse(c['id'].toString());
      if (id == _selectedClassId) {
        final String rawName = c['name']?.toString() ?? '';
        final String sec = c['section']?.toString() ?? '';
        currentClassLabel = formatShortClassName(rawName, section: sec);
        break;
      }
    }

    final bool hasSubjectSelected = _selectedSubjectName != null && _selectedSubjectName!.trim().isNotEmpty;
    final String currentSubjectLabel = hasSubjectSelected
        ? _selectedSubjectName!.trim()
        : (_subjectsList.isEmpty && !_isLoadingDropdowns ? 'No Subjects' : 'Select Subject');

    return Container(
      padding: EdgeInsets.only(bottom: bottomPadding),
      decoration: const BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(20),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Modal Handle Bar
            Center(
              child: Container(
                width: 40,
                height: 4,
                decoration: BoxDecoration(
                  color: Colors.grey.shade300,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
            ),
            const SizedBox(height: 16),

            // Modal Header Title in UPPERCASE
            Text(
              isEdit ? 'EDIT HOMEWORK' : 'ASSIGN HOMEWORK',
              style: const TextStyle(
                fontSize: 16,
                fontWeight: FontWeight.w900,
                letterSpacing: 0.4,
                color: Color(0xFF0F172A),
              ),
            ),

            const SizedBox(height: 14),

            // Equal-width Subject (left) & Class (right) downward dropdowns
            Row(
              children: [
                Expanded(
                  child: _buildDropdownField(
                    triggerKey: _subjectTriggerKey,
                    link: _subjectLayerLink,
                    icon: Icons.menu_book_rounded,
                    iconColor: Colors.indigo,
                    label: currentSubjectLabel,
                    isPlaceholder: !hasSubjectSelected,
                    isLoading: _isLoadingDropdowns && _subjectsList.isEmpty,
                    onTap: (_subjectsList.isEmpty || _isSubmitting) ? null : _openSubjectDropdown,
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: _buildDropdownField(
                    triggerKey: _classTriggerKey,
                    link: _classLayerLink,
                    icon: Icons.class_outlined,
                    iconColor: const Color(0xFF0F766E),
                    label: currentClassLabel,
                    isPlaceholder: _selectedClassId == null,
                    isLoading: _isLoadingDropdowns && _classesList.isEmpty,
                    onTap: (_classesList.isEmpty || _isSubmitting) ? null : _openClassDropdown,
                  ),
                ),
              ],
            ),

            const SizedBox(height: 14),

            // Description Field
            TextField(
              controller: _descController,
              maxLines: 4,
              decoration: InputDecoration(
                labelText: 'Description',
                hintText: 'e.g. Learn tables from 2 to 10.',
                alignLabelWithHint: true,
                prefixIcon: const Padding(
                  padding: EdgeInsets.only(bottom: 50),
                  child: Icon(Icons.description_outlined, color: Colors.indigo),
                ),
                border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
              ),
            ),

            const SizedBox(height: 16),

            // Attachments Section Header
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                const Text(
                  'Attachments (PDF / Images)',
                  style: TextStyle(
                    fontSize: 14,
                    fontWeight: FontWeight.bold,
                    color: Colors.black87,
                  ),
                ),
                TextButton.icon(
                  onPressed: (_isUploading || _isSubmitting) ? null : _pickAndUploadAttachment,
                  icon: const Icon(Icons.attach_file_rounded, size: 18),
                  label: const Text('Add File'),
                  style: TextButton.styleFrom(
                    foregroundColor: const Color(0xFFC26600),
                  ),
                ),
              ],
            ),

            // Upload Progress Status
            if (_isUploading)
              Container(
                margin: const EdgeInsets.only(bottom: 12),
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: Colors.indigo.shade50,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: Colors.indigo.shade100),
                ),
                child: Row(
                  children: [
                    const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(strokeWidth: 2, color: Colors.indigo),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Text(
                        _uploadStatusText ?? 'Uploading attachment...',
                        style: const TextStyle(
                          fontSize: 13,
                          fontWeight: FontWeight.w600,
                          color: const Color(0xFFC26600),
                        ),
                      ),
                    ),
                  ],
                ),
              ),

            // Uploaded Attachments List
            if (_attachments.isEmpty && !_isUploading)
              Container(
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: Colors.grey.shade50,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: Colors.grey.shade200),
                ),
                child: Center(
                  child: Text(
                    'No files attached yet.',
                    style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
                  ),
                ),
              )
            else
              Column(
                children: List.generate(_attachments.length, (index) {
                  final att = _attachments[index];
                  final name = att['file_name'] ?? 'File';
                  final type = att['file_type'] ?? 'file';
                  final isPdf = type == 'pdf' || name.toLowerCase().endsWith('.pdf');

                  return Container(
                    margin: const EdgeInsets.only(bottom: 8),
                    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                    decoration: BoxDecoration(
                      color: Colors.grey.shade50,
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: Colors.grey.shade200),
                    ),
                    child: Row(
                      children: [
                        Icon(
                          isPdf ? Icons.picture_as_pdf_rounded : Icons.image_rounded,
                          color: isPdf ? Colors.red.shade700 : Colors.indigo,
                          size: 22,
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: Text(
                            name,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600),
                          ),
                        ),
                        IconButton(
                          icon: const Icon(Icons.delete_outline_rounded, color: Colors.red, size: 20),
                          onPressed: (_isUploading || _isSubmitting) ? null : () => _removeAttachment(index),
                        ),
                      ],
                    ),
                  );
                }),
              ),

            const SizedBox(height: 20),

            // Submit Button
            ElevatedButton(
              onPressed: (_isUploading || _isSubmitting) ? null : _handleSubmit,
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFF0F766E),
                foregroundColor: Colors.white,
                padding: const EdgeInsets.symmetric(vertical: 14),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
              ),
              child: _isSubmitting
                  ? const SizedBox(
                      width: 22,
                      height: 22,
                      child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.white),
                    )
                  : Text(
                      isEdit ? 'UPDATE HOMEWORK' : 'ASSIGN HOMEWORK',
                      style: const TextStyle(
                        fontSize: 15,
                        fontWeight: FontWeight.bold,
                        letterSpacing: 0.4,
                      ),
                    ),
            ),
            const SizedBox(height: 10),
          ],
        ),
      ),
    );
  }
}
