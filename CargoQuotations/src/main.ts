import { bootstrapApplication } from '@angular/platform-browser';
import { provideHttpClient } from '@angular/common/http';
import { provideRouter } from '@angular/router';
import { App } from './app/app';

bootstrapApplication(App, {
  providers: [provideHttpClient(), provideRouter([
    { path: 'quotations', title: 'New quotation · Cargo Rush',
      loadComponent: () => import('./app/builder').then((module) => module.Builder) },
    { path: 'rate-cards/trucking', title: 'Trucking rates · Cargo Rush',
      loadComponent: () => import('./app/trucking-rate-cards').then((module) => module.TruckingRateCards) },
    { path: 'rate-cards', title: 'Rate cards · Cargo Rush',
      loadComponent: () => import('./app/rate-cards').then((module) => module.RateCards) },
    { path: 'saved', title: 'Saved quotations · Cargo Rush',
      loadComponent: () => import('./app/saved-quotes').then((module) => module.SavedQuotes) },
    {
      path: 'settings', title: 'Quotation settings · Cargo Rush',
      loadComponent: () => import('./app/quotation-settings-page').then((module) => module.QuotationSettingsPage),
    },
    { path: '', redirectTo: 'quotations', pathMatch: 'full' },
    { path: '**', redirectTo: 'quotations' },
  ])],
}).catch(console.error);
