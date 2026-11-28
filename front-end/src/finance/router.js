import { createRouter, createWebHistory } from 'vue-router'
import { useFinanceSession } from './session'
import Login from './views/Login.vue'
import Dashboard from './views/Dashboard.vue'
import Revenues from './views/Revenues.vue'
import Outflows from './views/Outflows.vue'
import Settings from './views/Settings.vue'
import Users from './views/Users.vue'
import Audit from './views/Audit.vue'
import AccessDenied from './views/AccessDenied.vue'
const itemProfits = () => import('./views/ItemProfitItems.vue')
const itemProfitReports = () => import('./views/ItemProfitReports.vue')
const itemProfitAnalytics = () => import('./views/ItemProfitAnalytics.vue')
export const itemProfitReportPermissions = ['view', 'reports.upload', 'reports.review', 'reports.approve', 'reports.correct'].map(p => `item_profits.${p}`)

export const router = createRouter({ history: createWebHistory(), scrollBehavior(to, from, savedPosition) {
  if (to.path !== from.path && to.path.startsWith('/item-profits')) {
    return savedPosition ?? { top: 0, left: 0 }
  }
}, routes: [
  { path: '/login', component: Login, meta: { public: true } },
  { path: '/forbidden', component: AccessDenied, meta: { title: 'الوصول غير متاح' } },
  { path: '/', component: Dashboard, meta: { permission: 'reports.view', title: 'لوحة التحكم' } },
  { path: '/reports', component: Dashboard, meta: { permission: 'reports.view', title: 'التقارير المالية' } },
  { path: '/revenues', component: Revenues, meta: { permission: 'revenues.view', title: 'الإيرادات اليومية' } },
  { path: '/expenses', component: Outflows, props: { kind: 'expenses' }, meta: { permission: 'expenses.view', title: 'المصروفات' } },
  { path: '/purchases', component: Outflows, props: { kind: 'purchases' }, meta: { permission: 'purchases.view', title: 'المشتريات' } },
  { path: '/suppliers', component: Settings, props: { kind: 'suppliers' }, meta: { permission: 'suppliers.view', title: 'الموردون' } },
  { path: '/settings', component: Settings, props: { kind: 'sources' }, meta: { permission: 'settings.manage', title: 'الإعدادات المالية' } },
  { path: '/users', component: Users, meta: { permission: 'users.manage', title: 'المستخدمون والصلاحيات' } },
  { path: '/audit', component: Audit, meta: { permission: 'audit.view', title: 'سجل التدقيق' } },
  { path: '/item-profits', component: itemProfitAnalytics, props: { mode: 'dashboard' }, meta: { permission: 'item_profits.view', title: 'أرباح الأصناف' } },
  { path: '/item-profits/analytics', component: itemProfitAnalytics, props: { mode: 'list' }, meta: { permission: 'item_profits.view', title: 'تحليل الأصناف' } },
  { path: '/item-profits/analytics/:uuid', component: itemProfitAnalytics, props: { mode: 'detail' }, meta: { permission: 'item_profits.view', title: 'أداء الصنف' } },
  { path: '/item-profits/items', component: itemProfits, meta: { anyPermissions: ['item_profits.view', 'item_profits.catalog.manage'], title: 'إدارة أصناف الأرباح' } },
  { path: '/item-profits/upload', component: () => import('./views/ItemProfitUpload.vue'), meta: { public: true, cashierUpload: true, title: 'رفع تقرير الكاشير' } },
  { path: '/item-profits/upload-link', component: () => import('./views/CashierUploadLink.vue'), meta: { permission: 'users.manage', title: 'رابط رفع الكاشير' } },
  { path: '/item-profits/reports', component: itemProfitReports, meta: { anyPermissions: itemProfitReportPermissions, title: 'تقارير أرباح الأصناف' } },
  { path: '/item-profits/reports/new', component: itemProfitReports, meta: { permission: 'item_profits.reports.upload', title: 'إضافة تقرير مبيعات' } },
  { path: '/item-profits/reports/:uuid', component: itemProfitReports, meta: { anyPermissions: itemProfitReportPermissions, title: 'مراجعة تقرير المبيعات' } },
  { path: '/:pathMatch(.*)*', redirect: '/' },
] })
router.beforeEach(async to => {
  const session = useFinanceSession()
  if (to.path === '/forbidden' || to.meta.cashierUpload) return true
  if (to.meta.public) return session.ready ? (session.can('item_profits.reports.import') && !session.can('revenues.view') ? '/item-profits/upload' : '/revenues') : true
  if (!session.token) return to.path.startsWith('/item-profits') ? { path: '/login', query: { next: to.path } } : '/login'
  if (!session.ready) {
    try { await session.load() } catch (error) { if ([401, 403].includes(error.response?.status)) session.clear(); return '/login' }
  }
  if ((to.meta.permission && !session.can(to.meta.permission)) || (to.meta.anyPermissions && !to.meta.anyPermissions.some(p => session.can(p)))) {
    return session.can('revenues.view') && to.path !== '/revenues' ? '/revenues' : '/forbidden'
  }
})
