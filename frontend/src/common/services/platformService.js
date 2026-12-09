import { apiClient } from './apiClient';

export const platformService = {
  async getSchools() {
    return apiClient.get('/api/platform/schools');
  },

  async createSchool(schoolData) {
    return apiClient.post('/api/platform/schools', schoolData);
  },

  async inviteSchool(inviteData) {
    return apiClient.post('/api/platform/invitations', inviteData);
  },

  async updateSchool(id, schoolData) {
    return apiClient.put(`/api/platform/schools/${id}`, schoolData);
  },

  async extendSubscription(id, extendData) {
    return apiClient.post(`/api/platform/schools/${id}/extend`, extendData);
  },

  async deleteSchool(id) {
    return apiClient.delete(`/api/platform/schools/${id}`);
  },

  async getPlans() {
    return apiClient.get('/api/platform/plans');
  },

  async createPlan(data) {
    return apiClient.post('/api/platform/plans', data);
  },

  async updatePlan(id, data) {
    return apiClient.put(`/api/platform/plans/${id}`, data);
  },

  async deletePlan(id) {
    return apiClient.delete(`/api/platform/plans/${id}`);
  },

  async getSchoolTeachers(id) {
    return apiClient.get(`/api/platform/schools/${id}/teachers`);
  },

  async getSchoolStudents(id) {
    return apiClient.get(`/api/platform/schools/${id}/students`);
  },

  async getSchoolSubscriptions(id) {
    return apiClient.get(`/api/platform/schools/${id}/subscriptions`);
  },

  async getSchoolAcademicYears(id) {
    return apiClient.get(`/api/platform/schools/${id}/academic-years`);
  },

  async getSchoolClasses(id) {
    return apiClient.get(`/api/platform/schools/${id}/classes`);
  },

  async getSubscriptions() {
    return apiClient.get('/api/platform/subscriptions');
  },

  async getAuditLogs() {
    return apiClient.get('/api/platform/subscription/audit-logs');
  },

  async getStats() {
    return apiClient.get('/api/platform/stats');
  },

  async getGrowthChart() {
    return apiClient.get('/api/platform/growth-chart');
  },

  async getSchoolStats(id) {
    return apiClient.get(`/api/platform/schools/${id}/stats`);
  },

  async getAdmins() {
    return apiClient.get('/api/platform/admins');
  },

  async createAdmin(data) {
    return apiClient.post('/api/platform/admins', data);
  },

  async getSchoolCredentials(id) {
    return apiClient.get(`/api/platform/schools/${id}/credentials`);
  },

  async updateSchoolCredentials(id, data) {
    return apiClient.put(`/api/platform/schools/${id}/credentials`, data);
  },

  async getUpgradePreview(id, planId) {
    return apiClient.get(`/api/platform/schools/${id}/upgrade-preview?plan_id=${planId}`);
  },

  async upgradeSchool(id, planId) {
    return apiClient.post(`/api/platform/schools/${id}/upgrade`, { plan_id: planId });
  },

  // Mobile app version control (Super Admin)
  async getAppVersion(platform = 'android') {
    return apiClient.get(`/api/platform/app-version?platform=${encodeURIComponent(platform)}`);
  },

  async publishAppVersion(payload) {
    return apiClient.post('/api/platform/app-version', payload);
  },

  // Database backups (Super Admin)
  async getBackups() {
    return apiClient.get('/api/platform/backups');
  },

  async createBackup() {
    return apiClient.post('/api/platform/backups', {});
  },

  /** part: 'database' | 'code' */
  async getBackupDownload(id, part = 'database') {
    return apiClient.get(`/api/platform/backups/${id}/download?part=${encodeURIComponent(part)}`);
  },

  async deleteBackup(id) {
    return apiClient.delete(`/api/platform/backups/${id}`);
  },

  /** Local-storage backups (dev): stream the file with the auth header and return a Blob. */
  async fetchBackupFile(id, part = 'database') {
    const token = localStorage.getItem('shiksha_pilot_token') || '';
    const res = await fetch(`/api/platform/backups/${id}/file?part=${encodeURIComponent(part)}`, {
      headers: { Authorization: `Bearer ${token}` },
    });
    if (!res.ok) {
      let msg = 'Failed to download backup.';
      try { msg = (await res.json())?.message || msg; } catch (_) {}
      throw new Error(msg);
    }
    return res.blob();
  },

  async getWebsiteLeads() {
    return apiClient.get('/api/platform/website-leads');
  },

  async deleteWebsiteLead(id) {
    return apiClient.delete(`/api/platform/website-leads/${id}`);
  },

  // Early access sign-ups for the Android app
  async getEarlyAccessRequests(params = {}) {
    const query = new URLSearchParams(
      Object.entries(params).filter(([, v]) => v !== '' && v != null)
    ).toString();
    return apiClient.get(`/api/platform/early-access${query ? `?${query}` : ''}`);
  },

  async updateEarlyAccessRequest(id, status, notes) {
    return apiClient.put(`/api/platform/early-access/${id}`, { status, notes });
  },

  async deleteEarlyAccessRequest(id) {
    return apiClient.delete(`/api/platform/early-access/${id}`);
  },
};
