import { Routes } from '@angular/router';

import { Layout } from './layout/layout';
import { authGuard } from './services/identity/auth.guard';

export const routes: Routes = [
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
        title: 'Shareholder overview · Cargo Rush',
        data: { title: 'Shareholder dashboard' },
        loadComponent: () => import('./pages/overview/overview.page').then((page) => page.OverviewPage),
      },
    ],
  },
  { path: '**', redirectTo: 'shareholder' },
];
