import 'package:flutter/material.dart';
import 'package:school_hub/services/http_service.dart' as http;
import '../constants/app_colors.dart';
import 'profile_avatar_view.dart';
import 'test_series_shared.dart';

class TeacherAccessSheet extends StatefulWidget {
  final String title;
  final String subtitle;
  final String heroTagPrefix;
  final String baseUrl;
  final String Function(String? rawUrl) resolveMediaUrl;
  final Future<List<Map<String, dynamic>>> Function() loadPermissions;
  final Future<void> Function(int staffId, bool canManage) onTogglePermission;

  const TeacherAccessSheet({
    super.key,
    required this.title,
    required this.subtitle,
    required this.heroTagPrefix,
    required this.baseUrl,
    required this.resolveMediaUrl,
    required this.loadPermissions,
    required this.onTogglePermission,
  });

  @override
  State<TeacherAccessSheet> createState() => _TeacherAccessSheetState();
}

class _TeacherAccessSheetState extends State<TeacherAccessSheet> {
  bool _loading = true;
  String _error = '';
  String _search = '';
  List<Map<String, dynamic>> _teachers = [];
  final Set<int> _savingIds = {};

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = '';
    });
    try {
      final list = await widget.loadPermissions();
      if (!mounted) return;
      setState(() {
        final Map<String, Map<String, dynamic>> deduped = {};
        for (final raw in list) {
          final t = Map<String, dynamic>.from(raw);
          final isPrin = t['is_principal'] == true ||
              (t['designation'] ?? '').toString().toLowerCase().contains('principal') ||
              (t['role'] ?? '').toString().toLowerCase().contains('principal');
          if (isPrin) continue;

          final phone = (t['phone'] ?? '').toString().replaceAll(RegExp(r'\D'), '');
          final key = phone.length >= 10
              ? phone.substring(phone.length - 10)
              : (t['name'] ?? '').toString().trim().toLowerCase();

          if (deduped.containsKey(key)) {
            if (t['can_manage'] == true) {
              deduped[key]!['can_manage'] = true;
            }
          } else {
            deduped[key] = t;
          }
        }
        _teachers = deduped.values.toList();
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _error = http.isNetworkError(e)
            ? http.kNetworkErrorMessage
            : http.formatErrorMessage(e);
        _loading = false;
      });
    }
  }

  Future<void> _toggleTeacher(Map<String, dynamic> teacher, bool newVal) async {
    final staffId = (teacher['staff_id'] as num).toInt();
    final oldVal = teacher['can_manage'] == true;
    setState(() {
      teacher['can_manage'] = newVal;
      _savingIds.add(staffId);
    });

    try {
      await widget.onTogglePermission(staffId, newVal);
      if (!mounted) return;
      setState(() {
        _savingIds.remove(staffId);
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        teacher['can_manage'] = oldVal;
        _savingIds.remove(staffId);
      });
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(http.isNetworkError(e)
              ? http.kNetworkErrorMessage
              : http.formatErrorMessage(e)),
          backgroundColor: AppColors.danger600,
          behavior: SnackBarBehavior.floating,
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final filtered = _teachers.where((t) {
      final isPrin = t['is_principal'] == true ||
          (t['designation'] ?? '').toString().toLowerCase().contains('principal') ||
          (t['role'] ?? '').toString().toLowerCase().contains('principal');
      if (isPrin) return false;
      if (_search.isEmpty) return true;
      final q = _search.toLowerCase();
      final name = (t['name'] ?? '').toString().toLowerCase();
      final subj = (t['designation'] ?? '').toString().toLowerCase();
      final phone = (t['phone'] ?? '').toString().toLowerCase();
      return name.contains(q) || subj.contains(q) || phone.contains(q);
    }).toList();

    return DraggableScrollableSheet(
      initialChildSize: 0.78,
      minChildSize: 0.5,
      maxChildSize: 0.94,
      builder: (_, scrollCtrl) {
        return Container(
          decoration: BoxDecoration(
            color: isDark ? AppColors.darkSurfaceRaised : Colors.white,
            borderRadius: const BorderRadius.vertical(top: Radius.circular(24)),
          ),
          child: Column(
            children: [
              const SizedBox(height: 10),
              Container(
                width: 44,
                height: 4,
                decoration: BoxDecoration(
                  color: isDark ? TsColors.darkBorder : AppColors.borderStrong,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(20, 14, 16, 10),
                child: Row(
                  children: [
                    const Icon(Icons.admin_panel_settings_rounded,
                        color: TsColors.accent),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            widget.title,
                            style: TextStyle(
                              fontSize: 17,
                              fontWeight: FontWeight.w800,
                              color: isDark
                                  ? AppColors.darkTextPrimary
                                  : AppColors.textPrimary,
                            ),
                          ),
                          Text(
                            widget.subtitle,
                            style: TextStyle(
                              fontSize: 12,
                              color: isDark
                                  ? AppColors.darkTextSecondary
                                  : AppColors.textMuted,
                            ),
                          ),
                        ],
                      ),
                    ),
                    IconButton(
                      onPressed: () => Navigator.pop(context),
                      icon: const Icon(Icons.close_rounded),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16),
                child: TextField(
                  onChanged: (v) => setState(() => _search = v.trim()),
                  decoration: InputDecoration(
                    hintText: 'Search teacher by name or subject...',
                    prefixIcon: const Icon(Icons.search_rounded, size: 20),
                    isDense: true,
                    filled: true,
                    fillColor: isDark
                        ? TsColors.darkSurfaceElevated
                        : AppColors.surfaceSunken,
                    border: OutlineInputBorder(
                      borderRadius: BorderRadius.circular(12),
                      borderSide: BorderSide.none,
                    ),
                  ),
                ),
              ),
              const SizedBox(height: 10),
              Expanded(
                child: _loading
                    ? const Center(child: CircularProgressIndicator())
                    : _error.isNotEmpty
                        ? Center(
                            child: Padding(
                              padding: const EdgeInsets.all(20),
                              child: Text(_error, textAlign: TextAlign.center),
                            ),
                          )
                        : filtered.isEmpty
                            ? const Center(child: Text('No teachers found.'))
                            : ListView.separated(
                                controller: scrollCtrl,
                                padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
                                itemCount: filtered.length,
                                separatorBuilder: (_, __) =>
                                    const SizedBox(height: 8),
                                itemBuilder: (_, i) {
                                  final t = filtered[i];
                                  final staffId = (t['staff_id'] as num).toInt();
                                  final isPrincipalStaff =
                                      t['is_principal'] == true;
                                  final canManage = t['can_manage'] == true;
                                  final saving = _savingIds.contains(staffId);
                                  final name = (t['name'] ?? 'Teacher').toString();
                                  final subj =
                                      (t['designation'] ?? '')
                                          .toString()
                                          .trim();

                                  return Container(
                                    padding: const EdgeInsets.symmetric(
                                        horizontal: 12, vertical: 10),
                                    decoration: BoxDecoration(
                                      color: isDark
                                          ? TsColors.darkSurfaceElevated
                                          : AppColors.surfaceSunken,
                                      borderRadius: BorderRadius.circular(14),
                                      border: Border.all(
                                        color: isDark
                                            ? TsColors.darkBorder
                                            : AppColors.borderSubtle,
                                      ),
                                    ),
                                    child: Row(
                                      children: [
                                        ProfileAvatarView(
                                          photoUrl: widget.resolveMediaUrl(
                                              t['photo_path']?.toString()),
                                          baseUrl: widget.baseUrl,
                                          name: name,
                                          size: 42,
                                          entityType: 'teacher',
                                          heroTag:
                                              '${widget.heroTagPrefix}_${staffId}_$name',
                                          fallbackColor: TsColors.accent,
                                          fallbackBgColor: TsColors.accentSoft,
                                          borderColor: TsColors.accentBorder,
                                          enableZoom: true,
                                        ),
                                        const SizedBox(width: 12),
                                        Expanded(
                                          child: Column(
                                            crossAxisAlignment:
                                                CrossAxisAlignment.start,
                                            children: [
                                              Text(
                                                name,
                                                style: TextStyle(
                                                  fontSize: 14,
                                                  fontWeight: FontWeight.w800,
                                                  color: isDark
                                                      ? AppColors.darkTextPrimary
                                                      : AppColors.textPrimary,
                                                ),
                                              ),
                                              Text(
                                                isPrincipalStaff
                                                    ? 'Principal (Always Allowed)'
                                                    : (subj.isNotEmpty
                                                        ? subj
                                                        : 'Teacher'),
                                                style: TextStyle(
                                                  fontSize: 11.5,
                                                  color: isDark
                                                      ? AppColors
                                                          .darkTextSecondary
                                                      : AppColors.textMuted,
                                                ),
                                              ),
                                            ],
                                          ),
                                        ),
                                        if (saving)
                                          const SizedBox(
                                            width: 24,
                                            height: 24,
                                            child: CircularProgressIndicator(
                                              strokeWidth: 2,
                                              color: TsColors.accent,
                                            ),
                                          )
                                        else
                                          Switch.adaptive(
                                            value: canManage,
                                            activeTrackColor: TsColors.accent,
                                            onChanged: isPrincipalStaff
                                                ? null
                                                : (v) => _toggleTeacher(t, v),
                                          ),
                                      ],
                                    ),
                                  );
                                },
                              ),
              ),
            ],
          ),
        );
      },
    );
  }
}
