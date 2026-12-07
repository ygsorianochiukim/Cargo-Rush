import { inject } from '@angular/core';
import { Router, Routes } from '@angular/router';

import { authGuard } from './services/identity/auth.guard';
import { Layout } from './layout/layout';

export const routes: Routes = [
  {
    path: 'login',
    title: 'Sign in · Cargo Rush Marketing',
    loadComponent: () => import('./pages/auth/login.page').then((page) => page.LoginPage),
  },
  {
    path: 'marketing',
    component: Layout,
    canActivate: [authGuard],
    children: [
      {
        path: '',
        pathMatch: 'full',
        title: 'Marketing dashboard · Cargo Rush',
        data: { title: 'Marketing dashboard' },
        runGuardsAndResolvers: 'paramsOrQueryParamsChange',
        canActivate: [
          (route) => {
            const plan = route.queryParamMap.get('plan');
            return plan
              ? inject(Router).createUrlTree(['/marketing/plans'], { queryParams: { plan } })
              : true;
          },
        ],
        loadComponent: () =>
          import('./pages/marketing/dashboard.page').then((page) => page.DashboardPage),
      },
      {
        path: 'analytics',
        title: 'Marketing analytics · Cargo Rush',
        data: { title: 'Marketing analytics' },
        loadComponent: () => import('./pages/marketing/analytics.page').then((page) => page.AnalyticsPage),
      },
      {
        path: 'prospects',
        title: 'Prospecting · Cargo Rush',
        data: { title: 'Prospecting' },
        loadComponent: () => import('./pages/marketing/prospects.page').then((page) => page.ProspectsPage),
      },
      {
        path: 'leads',
        title: 'Marketing leads · Cargo Rush',
        data: { title: 'Marketing leads' },
        loadComponent: () => import('./pages/marketing/leads.page').then((page) => page.LeadsPage),
      },
      {
        path: 'plans',
        title: 'Campaign plans · Cargo Rush',
        data: { title: 'Campaign plans' },
        loadComponent: () =>
          import('./pages/marketing/marketing-plans').then((page) => page.MarketingPlans),
      },
      {
        path: 'posts',
        title: 'Single posts · Cargo Rush',
        data: { title: 'Single posts' },
        loadComponent: () =>
          import('./pages/marketing/marketing.page').then((page) => page.MarketingPage),
      },
      {
        path: 'hiring',
        title: 'Hiring · Cargo Rush',
        data: { title: 'Hiring', hiringOnly: true },
        loadComponent: () =>
          import('./pages/marketing/marketing.page').then((page) => page.MarketingPage),
      },
      {
        path: 'reels',
        title: 'Reel Studio · Cargo Rush',
        data: { title: 'Reel Studio' },
        loadComponent: () => import('./pages/marketing/reels.page').then((page) => page.ReelsPage),
      },
      {
        path: 'brand',
        title: 'Brand profile · Cargo Rush',
        data: { title: 'Brand profile', brandOnly: true },
        loadComponent: () =>
          import('./pages/marketing/marketing.page').then((page) => page.MarketingPage),
      },
      {
        path: 'publishing',
        title: 'Publishing settings · Cargo Rush',
        data: { title: 'Publishing settings', publishingOnly: true },
        loadComponent: () =>
          import('./pages/marketing/marketing-plans').then((page) => page.MarketingPlans),
      },
    ],
  },
  { path: '**', redirectTo: 'marketing' },
];
