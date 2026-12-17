import { Routes } from '@angular/router';

import { Layout } from './layout/layout';
import { authGuard } from './services/identity/auth.guard';

export const routes: Routes = [
  {
    path: 'shareholder/shares/certificates/:id',
    title: 'Share certificate · Cargo Rush',
    canActivate: [authGuard],
    loadComponent: () => import('./pages/shares/share-certificate.page').then((page) => page.ShareCertificatePage),
  },
  {
    path: 'login',
    title: 'Sign in · Cargo Rush Shareholders',
    loadComponent: () => import('./pages/auth/login.page').then((page) => page.LoginPage),
  },
  {
    path: 'shareholder',
    component: Layout,
    canActivate: [authGuard],
    children: [
      {
        path: '',
        pathMatch: 'full',
        title: 'Shareholder overview · Cargo Rush',
        data: { title: 'Shareholder dashboard' },
        loadComponent: () => import('./pages/overview/overview.page').then((page) => page.OverviewPage),
      },
      {
        path: 'shares',
        title: 'Shares · Cargo Rush',
        data: { title: 'Shares' },
        loadComponent: () => import('./pages/shares/shares.page').then((page) => page.SharesPage),
      },
      {
        path: 'financial-activity',
        title: 'Financial Activity · Cargo Rush',
        data: { title: 'Financial Activity' },
        loadComponent: () =>
          import('./pages/financial-activity/financial-activity.page').then((page) => page.FinancialActivityPage),
      },
      {
        path: 'financial-statistics',
        title: 'Financial Statistics · Cargo Rush',
        data: { title: 'Financial Statistics' },
        loadComponent: () =>
          import('./pages/financial-statistics/financial-statistics.page').then((page) => page.FinancialStatisticsPage),
      },
      {
        path: 'quarterly-summary',
        title: 'Quarterly Summary · Cargo Rush',
        data: { title: 'Quarterly Summary' },
        loadComponent: () =>
          import('./pages/quarterly-summary/quarterly-summary.page').then((page) => page.QuarterlySummaryPage),
      },
      {
        path: 'documents',
        title: 'Documents · Cargo Rush',
        data: { title: 'Documents' },
        loadComponent: () => import('./pages/documents/documents.page').then((page) => page.DocumentsPage),
      },
      {
        path: 'resolutions',
        title: 'Resolutions · Cargo Rush',
        data: { title: 'Resolutions' },
        loadComponent: () => import('./pages/resolutions/resolutions.page').then((page) => page.ResolutionsPage),
      },
      {
        path: 'cash-flow',
        title: 'Cash Flow · Cargo Rush',
        data: { title: 'Cash Flow' },
        loadComponent: () => import('./pages/cash-flow/cash-flow.page').then((page) => page.CashFlowPage),
      },
    ],
  },
  { path: '**', redirectTo: 'shareholder' },
];
