import { inject } from '@angular/core';
import { Router, Routes } from '@angular/router';

import { authGuard, developerGuard, guestGuard, marketingGuard, settingsGuard, virtualOperationsGuard } from './services/identity/auth.guard';
import { IdentityService } from './services/identity/identity.service';

export const routes: Routes = [
  {
    path: 'install',
    title: 'Install Cargo Rush Owners',
    loadComponent: () => import('./pages/install/install.page').then((m) => m.InstallPage),
  },
  {
    path: 'login',
    title: 'Sign In · Cargo Rush',
    canActivate: [guestGuard],
    loadComponent: () => import('./pages/auth/login.page').then((m) => m.LoginPage),
  },

  {
    path: 'register',
    title: 'Register Your Company · Cargo Rush',
    canActivate: [guestGuard],
    loadComponent: () => import('./pages/auth/register.page').then((m) => m.RegisterPage),
  },

  {
    path: 'forgot-password',
    title: 'Forgotten Password · Cargo Rush',
    canActivate: [guestGuard],
    loadComponent: () =>
      import('./pages/auth/forgot-password.page').then((m) => m.ForgotPasswordPage),
  },
  {
    path: 'reset-password',
    title: 'Choose A New Password · Cargo Rush',
    canActivate: [guestGuard],
    loadComponent: () =>
      import('./pages/auth/reset-password.page').then((m) => m.ResetPasswordPage),
  },

  {
    path: '',
    loadComponent: () => import('./layout/layout').then((m) => m.Layout),
    canActivate: [authGuard],
    children: [
      { path: '', pathMatch: 'full', redirectTo: 'dashboard' },

      {
        path: 'dashboard',
        title: 'Dashboard · Cargo Rush',
        data: { title: 'Dashboard' },
        loadComponent: () => import('./pages/home/home.page').then((m) => m.HomePage),
      },
      {
        path: 'fleet-dashboard',
        title: 'Fleet Dashboard · Cargo Rush',
        data: { title: 'Fleet Dashboard' },
        loadComponent: () =>
          import('./pages/dashboard/dashboard.page').then((m) => m.DashboardPage),
      },
      {
        path: 'truck-dashboard',
        title: 'Truck Dashboard · Cargo Rush',
        data: { title: 'Truck Dashboard' },
        loadComponent: () =>
          import('./pages/truck-dashboard/truck-dashboard.page').then((m) => m.TruckDashboardPage),
      },
      {
        path: 'gps',
        title: 'GPS Dashboard · Cargo Rush',
        data: { title: 'GPS Dashboard' },
        loadComponent: () => import('./pages/gps/gps.page').then((m) => m.GpsPage),
      },
      {
        path: 'trips/:trip/ticket',
        title: 'Trip Ticket · Cargo Rush',
        data: { title: 'Trip Ticket' },
        loadComponent: () =>
          import('./pages/trip-ticket/trip-ticket.page').then((m) => m.TripTicketPage),
      },
      {
        path: 'trips',
        title: 'Trip Management · Cargo Rush',
        data: { title: 'Trip Management' },
        loadComponent: () => import('./pages/trips/trips.page').then((m) => m.TripsPage),
      },
      {
        path: 'dispatch',
        title: 'Dispatch Monitoring · Cargo Rush',
        data: { title: 'Dispatch Monitoring' },
        loadComponent: () => import('./pages/dispatch/dispatch.page').then((m) => m.DispatchPage),
      },
      {
        path: 'stores',
        title: 'Store Management · Cargo Rush',
        data: { title: 'Store Management' },
        loadComponent: () => import('./pages/stores/stores.page').then((m) => m.StoresPage),
      },
      {
        path: 'delivery-logs',
        title: 'Delivery Logs · Cargo Rush',
        data: { title: 'Delivery Logs' },
        loadComponent: () =>
          import('./pages/delivery-logs/delivery-logs.page').then((m) => m.DeliveryLogsPage),
      },

      {
        path: 'vehicles',
        title: 'Vehicle Management · Cargo Rush',
        data: { title: 'Vehicle Management' },
        loadComponent: () => import('./pages/vehicles/vehicles.page').then((m) => m.VehiclesPage),
      },
      {
        path: 'drivers',
        title: 'Drivers Management · Cargo Rush',
        data: { title: 'Drivers Management' },
        loadComponent: () => import('./pages/drivers/drivers.page').then((m) => m.DriversPage),
      },
      {
        path: 'helpers',
        title: 'Helpers Management · Cargo Rush',
        data: { title: 'Helpers Management' },
        loadComponent: () => import('./pages/helpers/helpers.page').then((m) => m.HelpersPage),
      },
      {
        path: 'truckers',
        title: 'Truckers · Cargo Rush',
        data: { title: 'Truckers' },
        loadComponent: () => import('./pages/truckers/truckers.page').then((m) => m.TruckersPage),
      },
      {
        path: 'payables',
        title: 'Payables · Cargo Rush',
        data: { title: 'Payables' },
        loadComponent: () => import('./pages/payables/payables.page').then((m) => m.PayablesPage),
      },
      {
        path: 'treasury/dashboard',
        title: 'Treasury Dashboard · Cargo Rush',
        data: { title: 'Treasury Dashboard' },
        canActivate: [() => inject(IdentityService).can('finance.view') || inject(Router).createUrlTree(['/'])],
        loadComponent: () =>
          import('./pages/treasury/treasury-dashboard.page').then((m) => m.TreasuryDashboardPage),
      },
      {
        path: 'coop/dashboard',
        title: 'COOP Dashboard · Cargo Rush',
        data: { title: 'COOP Dashboard' },
        canActivate: [() => inject(IdentityService).can('finance.view') || inject(Router).createUrlTree(['/'])],
        loadComponent: () => import('./pages/coop/coop-dashboard.page').then((m) => m.CoopDashboardPage),
      },
      {
        path: 'treasury/coop',
        title: 'COOP · Cargo Rush',
        data: { title: 'COOP' },
        canActivate: [() => inject(IdentityService).can('finance.view') || inject(Router).createUrlTree(['/'])],
        loadComponent: () => import('./pages/treasury/coop.page').then((m) => m.CoopPage),
      },
      {
        path: 'treasury/fund-releases',
        title: 'Cash Advance and Loan Releases · Cargo Rush',
        data: { title: 'Cash Advance and Loan Releases' },
        canActivate: [() => inject(IdentityService).has('finance.funds.release') || inject(Router).createUrlTree(['/'])],
        loadComponent: () => import('./pages/treasury/fund-releases.page').then((m) => m.FundReleasesPage),
      },
      {
        path: 'budget-requisitions',
        title: 'Budget Requests · Cargo Rush',
        data: { title: 'Budget Requests' },
        canActivate: [() => {
          const identity = inject(IdentityService);
          const canApprove = identity.me()?.permissions.includes('finance.budget.approve');
          return !identity.can('finance.view') && canApprove
            ? inject(Router).createUrlTree(['/budget-approvals'])
            : true;
        }],
        loadComponent: () =>
          import('./pages/budget-requisitions/budget-requisitions.page').then((m) => m.BudgetRequisitionsPage),
      },
      {
        path: 'budget-approvals',
        title: 'Budget Approvals · Cargo Rush',
        data: { title: 'Budget Approvals', view: 'approvals' },
        loadComponent: () =>
          import('./pages/budget-requisitions/budget-requisitions.page').then((m) => m.BudgetRequisitionsPage),
      },
      {
        path: 'fuel',
        title: 'Fuel Expense · Cargo Rush',
        data: { title: 'Fuel Expense Monitoring' },
        loadComponent: () => import('./pages/fuel/fuel.page').then((m) => m.FuelPage),
      },

      {
        path: 'monitoring',
        title: 'Trip Monitoring · Cargo Rush',
        data: { title: 'Daily Trip Monitoring' },
        loadComponent: () =>
          import('./pages/monitoring/monitoring.page').then((m) => m.MonitoringPage),
      },
      {
        path: 'profitability',
        title: 'Profitability · Cargo Rush',
        data: { title: 'Profitability' },
        loadComponent: () =>
          import('./pages/profitability/profitability.page').then((m) => m.ProfitabilityPage),
      },
      {
        path: 'summary',
        title: 'Quarterly Summary · Cargo Rush',
        data: { title: 'Quarterly Summary' },
        loadComponent: () => import('./pages/summary/summary.page').then((m) => m.SummaryPage),
      },
      {
        path: 'truck-report',
        title: 'Truck Report · Cargo Rush',
        data: { title: 'Truck Report' },
        loadComponent: () =>
          import('./pages/truck-report/truck-report.page').then((m) => m.TruckReportPage),
      },
      {
        path: 'payment-sources',
        title: 'Wallets & Cards · Cargo Rush',
        data: { title: 'Wallets & Cards' },
        loadComponent: () =>
          import('./pages/payment-sources/payment-sources.page').then((m) => m.PaymentSourcesPage),
      },
      {
        path: 'expenses',
        title: 'Expenses · Cargo Rush',
        data: { title: 'Expenses' },
        loadComponent: () => import('./pages/expenses/expenses.page').then((m) => m.ExpensesPage),
      },
      {
        path: 'expenses/receipt-archive',
        title: 'Expense Archive · Cargo Rush',
        data: { title: 'Expense Archive' },
        loadComponent: () =>
          import('./pages/expenses/expense-archive.page').then((m) => m.ExpenseArchivePage),
      },
      {
        path: 'expenses/receipt-edit/:receipt',
        title: 'Update Expense Receipt · Cargo Rush',
        data: { title: 'Update Expense Receipt' },
        loadComponent: () =>
          import('./pages/expenses/receipt-edit.page').then((m) => m.ReceiptEditPage),
      },
      {
        path: 'asset-inventory',
        title: 'Asset Inventory · Cargo Rush',
        data: { title: 'Asset Inventory' },
        loadComponent: () =>
          import('./pages/assets/asset-inventory.page').then((m) => m.AssetInventoryPage),
      },
      {
        path: 'assets',
        title: 'Asset List · Cargo Rush',
        data: { title: 'Asset List' },
        loadComponent: () => import('./pages/assets/assets.page').then((m) => m.AssetsPage),
      },
      {
        path: 'asset-monitoring',
        title: 'Asset Monitoring · Cargo Rush',
        data: { title: 'Asset Monitoring' },
        loadComponent: () =>
          import('./pages/assets/asset-monitoring.page').then((m) => m.AssetMonitoringPage),
      },
      {
        path: 'asset-reassignment',
        title: 'Asset Re-assignment · Cargo Rush',
        data: { title: 'Asset Re-assignment' },
        loadComponent: () =>
          import('./pages/assets/asset-reassignment.page').then((m) => m.AssetReassignmentPage),
      },
      {
        path: 'asset-report',
        title: 'Asset Report · Cargo Rush',
        data: { title: 'Asset Report' },
        loadComponent: () =>
          import('./pages/assets/asset-report.page').then((m) => m.AssetReportPage),
      },
      {
        path: 'billing/:invoice',
        title: 'Invoice · Cargo Rush',
        data: { title: 'Invoice' },
        loadComponent: () => import('./pages/invoice/invoice.page').then((m) => m.InvoicePage),
      },
      {
        path: 'statements',
        title: 'Financial Statements · Cargo Rush',
        data: { title: 'Financial Statements' },
        loadComponent: () =>
          import('./pages/statements/statements.page').then((m) => m.StatementsPage),
      },
      {
        path: 'journal',
        title: 'General Journal · Cargo Rush',
        data: { title: 'General Journal' },
        loadComponent: () => import('./pages/journal/journal.page').then((m) => m.JournalPage),
      },
      {
        path: 'ledger',
        title: 'General Ledger · Cargo Rush',
        data: { title: 'General Ledger' },
        loadComponent: () => import('./pages/ledger/ledger.page').then((m) => m.LedgerPage),
      },
      {
        path: 'accounts',
        title: 'Chart of Accounts · Cargo Rush',
        data: { title: 'Chart of Accounts' },
        loadComponent: () => import('./pages/accounts/accounts.page').then((m) => m.AccountsPage),
      },
      {
        path: 'sales',
        title: 'Sales Report · Cargo Rush',
        data: { title: 'Sales Report' },
        loadComponent: () => import('./pages/sales/sales.page').then((m) => m.SalesPage),
      },

      {
        path: 'customers',
        title: 'Customer Management · Cargo Rush',
        data: { title: 'Customer Management' },
        loadComponent: () =>
          import('./pages/customers/customers.page').then((m) => m.CustomersPage),
      },
      {
        path: 'billing',
        title: 'Billing & Invoice · Cargo Rush',
        data: { title: 'Billing & Invoice' },
        loadComponent: () => import('./pages/billing/billing.page').then((m) => m.BillingPage),
      },
      {
        path: 'suppliers',
        title: 'Suppliers · Cargo Rush',
        data: { title: 'Suppliers' },
        loadComponent: () =>
          import('./pages/suppliers/suppliers.page').then((m) => m.SuppliersPage),
      },
      {
        path: 'maintenance',
        title: 'Truck Maintenance · Cargo Rush',
        data: { title: 'Truck Maintenance' },
        loadComponent: () =>
          import('./pages/maintenance/maintenance.page').then((m) => m.MaintenancePage),
      },
      {
        path: 'quotations/requests',
        canActivate: [() => {
          const identity = inject(IdentityService);
          return identity.has('pricing.view') || identity.has('pricing.manage') || inject(Router).createUrlTree(['/quotations']);
        }],
        title: 'Request Quotation · Cargo Rush',
        data: { title: 'Request Quotation', requestQuotations: true },
        loadComponent: () =>
          import('./pages/pricing/quotations-workspace').then((m) => m.QuotationsWorkspace),
      },
      {
        path: 'quotations',
        canActivate: [(route) => route.queryParamMap.get('tab') !== 'settings'
          || !inject(IdentityService).has('pricing.manage')
          || inject(Router).createUrlTree(['/settings'], { queryParams: { category: 'billing-and-pricing' } })],
        title: 'Quotations · Cargo Rush',
        data: { title: 'Quotations' },
        loadComponent: () =>
          import('./pages/pricing/quotations-workspace').then((m) => m.QuotationsWorkspace),
      },
      {
        path: 'pricing',
        title: 'Rate Card · Cargo Rush',
        data: { title: 'Rate Card', rateCardHome: true },
        loadComponent: () => import('./pages/pricing/customer-pricing.page').then((m) => m.CustomerPricingPage),
      },
      {
        path: 'customer-pricing',
        canActivate: [(route) => {
          const identity = inject(IdentityService);
          const router = inject(Router);
          if (!identity.has('pricing.view')) return router.createUrlTree(['/dashboard']);
          return identity.customerPricingEnabled() || route.queryParamMap.get('view') === 'default'
            || router.createUrlTree(['/pricing']);
        }],
        title: 'Customer Pricing · Cargo Rush',
        data: { title: 'Customer Pricing' },
        loadComponent: () => import('./pages/pricing/customer-pricing.page').then((m) => m.CustomerPricingPage),
      },

      {
        path: 'employees',
        title: 'Employees · Cargo Rush',
        data: { title: 'Employees' },
        loadComponent: () =>
          import('./pages/employees/employees.page').then((m) => m.EmployeesPage),
      },
      {
        path: 'job-positions',
        title: 'Job Positions · Cargo Rush',
        data: { title: 'Job Positions' },
        loadComponent: () =>
          import('./pages/job-positions/job-positions.page').then((m) => m.JobPositionsPage),
      },
      {
        path: 'employees/:employeeId',
        title: 'Employee Profile · Cargo Rush',
        data: { title: 'Employee Profile' },
        loadComponent: () =>
          import('./pages/employees/employees.page').then((m) => m.EmployeesPage),
      },
      {
        path: 'virtual-operations',
        canActivate: [virtualOperationsGuard],
        title: 'Virtual Operations Center · Cargo Rush',
        data: { title: 'Virtual Operations Center' },
        loadComponent: () =>
          import('./pages/virtual-operations/virtual-operations.page').then((m) => m.VirtualOperationsPage),
      },
      {
        path: 'applicants',
        title: 'Applicants · Cargo Rush',
        data: { title: 'Applicants' },
        loadComponent: () =>
          import('./pages/applicants/applicants.page').then((m) => m.ApplicantsPage),
      },
      {
        path: 'time-off',
        title: 'Leave & Undertime · Cargo Rush',
        data: { title: 'Leave & Undertime' },
        loadComponent: () => import('./pages/time-off/time-off.page').then((m) => m.TimeOffPage),
      },
      {
        path: 'performance',
        title: 'Performance · Cargo Rush',
        data: { title: 'Performance' },
        loadComponent: () =>
          import('./pages/performance/performance.page').then((m) => m.PerformancePage),
      },
      {
        path: 'emart',
        title: 'Mart Products · Cargo Rush',
        data: { title: 'Mart Products' },
        loadComponent: () => import('./pages/emart/emart.page').then((m) => m.EmartPage),
      },
      {
        path: 'payroll',
        title: 'Office Payroll · Cargo Rush',
        data: { title: 'Office Payroll', scope: 'office' },
        loadComponent: () => import('./pages/payroll/payroll.page').then((m) => m.PayrollPage),
      },
      {
        path: 'payroll/thirteenth-month',
        title: '13th Month Pay · Cargo Rush',
        data: { title: '13th Month Pay' },
        loadComponent: () => import('./pages/payroll/thirteenth-month.page').then((m) => m.ThirteenthMonthPage),
      },
      {
        path: 'payroll/crew',
        title: 'Crew Payroll · Cargo Rush',
        data: { title: 'Crew Payroll' },
        runGuardsAndResolvers: 'paramsOrQueryParamsChange',
        canActivate: [(route) => {
          const view = route.queryParamMap.get('view');
          return route.queryParamMap.has('run') || view === 'runs' || view === 'history'
            ? inject(Router).createUrlTree(['/payroll/crew/history'], { queryParams: route.queryParams })
            : true;
        }],
        loadComponent: () => import('./pages/payroll/crew-trips.page').then((m) => m.CrewTripsPage),
      },
      {
        path: 'payroll/crew/history',
        title: 'Crew Payroll History · Cargo Rush',
        data: { title: 'Crew Payroll', scope: 'crew' },
        loadComponent: () => import('./pages/payroll/payroll.page').then((m) => m.PayrollPage),
      },
      {
        path: 'payroll/cash-advance',
        title: 'Cash Advance · Cargo Rush',
        data: { title: 'Cash Advance', kind: 'cash_advance' },
        loadComponent: () => import('./pages/payroll/crew-deductions.page').then((m) => m.CrewDeductionsPage),
      },
      {
        path: 'payroll/loans',
        title: 'Loans · Cargo Rush',
        data: { title: 'Loans', kind: 'loan' },
        loadComponent: () => import('./pages/payroll/crew-deductions.page').then((m) => m.CrewDeductionsPage),
      },
      {
        path: 'payroll/mart-utang',
        title: 'Mart Utang · Cargo Rush',
        data: { title: 'Mart Utang' },
        loadComponent: () => import('./pages/payroll/mart-utang.page').then((m) => m.MartUtangPage),
      },
      {
        path: 'crew-pay-report',
        title: 'Crew Pay Report · Cargo Rush',
        data: { title: 'Crew Pay Report' },
        loadComponent: () =>
          import('./pages/crew-pay-report/crew-pay-report.page').then((m) => m.CrewPayReportPage),
      },
      {
        path: 'owner-pay-report',
        title: 'Truck Owner Pay · Cargo Rush',
        data: { title: 'Truck Owner Pay' },
        loadComponent: () =>
          import('./pages/owner-pay-report/owner-pay-report.page').then(
            (m) => m.OwnerPayReportPage,
          ),
      },
      {
        path: 'access',
        pathMatch: 'full',
        redirectTo: '/settings?category=access-and-people',
      },
      {
        path: 'zoning',
        pathMatch: 'full',
        redirectTo: '/settings?category=fleet-and-operations',
      },
      {
        path: 'assistant-settings',
        pathMatch: 'full',
        redirectTo: ({ queryParams }) => inject(Router).createUrlTree(['/settings'], {
          queryParams: { category: 'assistant', section: queryParams['category'] },
        }),
      },
      {
        path: 'marketing',
        canActivate: [marketingGuard],
        title: 'Marketing · Cargo Rush',
        data: { title: 'Marketing' },
        loadComponent: () => import('./pages/marketing-link.page').then((m) => m.MarketingLinkPage),
      },
      {
        path: 'portal-access',
        pathMatch: 'full',
        redirectTo: '/settings?category=portal-access',
      },
      {
        path: 'settings',
        canActivate: [settingsGuard],
        title: 'Settings · Cargo Rush',
        data: { title: 'Settings' },
        loadComponent: () => import('./pages/settings/developer-settings.page').then((m) => m.DeveloperSettingsPage),
      },
      {
        path: 'automation',
        canActivate: [developerGuard],
        title: 'Automation Dashboard · Cargo Rush',
        data: { title: 'Automation Dashboard' },
        loadComponent: () =>
          import('./pages/automation/automation.page').then((m) => m.AutomationPage),
      },
      {
        path: 'benefits',
        pathMatch: 'full',
        redirectTo: '/settings?category=cutoffs-and-benefits',
      },
      {
        path: 'categories',
        pathMatch: 'full',
        redirectTo: '/settings?category=fleet-and-operations',
      },
      {
        path: 'printables',
        pathMatch: 'full',
        redirectTo: '/settings?category=printables',
      },

      {
        path: 'incidents',
        title: 'Incident Management · Cargo Rush',
        data: { title: 'Incident Management' },
        loadComponent: () =>
          import('./pages/incidents/incidents.page').then((m) => m.IncidentsPage),
      },
      {
        path: 'tickets',
        title: 'My Tickets · Cargo Rush',
        data: { title: 'My Tickets' },
        loadComponent: () => import('./pages/developer-tickets/tickets.page').then((m) => m.TicketsPage),
      },
      {
        path: 'developer-tickets',
        canActivate: [developerGuard],
        title: 'Reported Issues · Cargo Rush',
        data: { title: 'Reported Issues', review: true },
        loadComponent: () => import('./pages/developer-tickets/tickets.page').then((m) => m.TicketsPage),
      },
      {
        path: 'notifications',
        title: 'Notifications · Cargo Rush',
        data: { title: 'Notification Management' },
        loadComponent: () =>
          import('./pages/notifications/notifications.page').then((m) => m.NotificationsPage),
      },

      { path: '**', redirectTo: 'dashboard' },
    ],
  },
];
