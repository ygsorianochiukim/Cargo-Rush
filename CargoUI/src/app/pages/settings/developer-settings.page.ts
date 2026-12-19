import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';

import { isFreightMode } from '../../../../../shared/quotations/freight-rate-editor';
import { freightCategory, MODES, SERVICES } from '../../../../../shared/quotations/rates';
import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';
import { DiscordBotSettings } from '../../shared/discord-bot-settings';
import { AccessPage } from '../access/access.page';
import { PortalAccessPage } from '../access/portal-access.page';
import { InvoiceEmailSettings } from '../automation/invoice-email-settings';
import { AssistantPage } from './assistant.page';
import { BenefitsPage } from './benefits.page';
import { CategoriesPage } from './categories.page';
import { FreightRateSettings } from './freight-rate-settings';
import { OfficeAgentSettings } from './office-agent-settings';
import { PayrollDeductionSettings } from './payroll-deduction-settings';
import { PrintablesPage } from './printables.page';
import { PublishedPricingSettingsCard } from './published-pricing-settings';
import { QuoteSettings } from './quote-settings';
import { RouteQuotationSettings } from './route-quotation-settings';
import { SettingsCategoryLink, SettingsCategoryNav } from './settings-category-nav';
import { ZoningPage } from './zoning.page';

interface SettingsCategory extends SettingsCategoryLink {
  permission: 'developer' | 'company' | 'access' | 'billing';
}

const categories: SettingsCategory[] = [
  { id: 'loans-and-advances', label: 'Loans & cash advances', icon: 'wallet', permission: 'developer' },
  { id: 'cutoffs-and-benefits', label: 'Cutoffs & benefits', icon: 'calendar', permission: 'company' },
  { id: 'billing-and-pricing', label: 'Billing & pricing', icon: 'billing', permission: 'billing' },
  { id: 'fleet-and-operations', label: 'Fleet & operations', icon: 'route', permission: 'company' },
  { id: 'printables', label: 'Printables', icon: 'clipboard', permission: 'company' },
  { id: 'access-and-people', label: 'Roles & job positions', icon: 'shield', permission: 'access' },
  { id: 'portal-access', label: 'Portal access', icon: 'customers', permission: 'developer' },
  { id: 'assistant', label: 'Assistant', icon: 'gauge', permission: 'company' },
  { id: 'integrations', label: 'Automation & integrations', icon: 'gauge', permission: 'developer' },
];

@Component({
  selector: 'app-developer-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AccessPage, AssistantPage, BenefitsPage, Card, CategoriesPage, DiscordBotSettings, FreightRateSettings, InvoiceEmailSettings,
    OfficeAgentSettings, PayrollDeductionSettings, PortalAccessPage, PrintablesPage, PublishedPricingSettingsCard,
    QuoteSettings, RouteQuotationSettings, RouterLink, SettingsCategoryNav, ZoningPage],
  templateUrl: './developer-settings.page.html',
})
export class DeveloperSettingsPage {
  private readonly identity = inject(IdentityService);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });

  protected readonly developer = computed(() => this.identity.me()?.permissions.includes('automation.manage') === true);
  protected readonly pricing = computed(() => this.identity.has('pricing.manage'));
  protected readonly canViewRates = computed(() => this.identity.has('pricing.view'));
  protected readonly freightCategories = MODES;
  protected readonly freight = computed(() => freightCategory(this.params().get('freight')));
  protected readonly companyFreightMode = computed(() => {
    const mode = this.freight().id;
    return isFreightMode(mode) ? mode : null;
  });
  protected readonly freightServices = computed(() => SERVICES.filter(({ mode }) => mode === this.freight().id));
  protected readonly truckingOpened = signal(false);
  protected readonly marketing = computed(() => this.identity.me()?.portal_access?.marketing === true);
  protected readonly categories = computed(() => {
    const visible = {
      developer: this.developer(),
      company: this.identity.has('company.manage'),
      access: this.identity.has('access.view'),
      billing: this.developer() || this.pricing(),
    };
    return categories.filter((category) => visible[category.permission]);
  });
  protected readonly selected = computed<SettingsCategory | undefined>(() => {
    const id = this.params().get('category');
    const available = this.categories();
    return available.find((category) => category.id === id) ?? available[0];
  });
  private readonly visited = signal(new Set<string>());

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe(() => {
      const selected = this.selected();
      if (selected) this.visited.update((visited) => new Set([...visited, selected.id]));
      if (selected?.id === 'billing-and-pricing' && this.freight().id === 'truck') this.truckingOpened.set(true);
    });
  }

  protected opened(id: string): boolean {
    return this.selected()?.id === id || this.visited().has(id);
  }
}
