import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';

interface Product {
  id: string;
  barcode: string | null;
  name: string;
  category: string;
  price_cents: number;
  stock: number;
  active: boolean;
}

@Component({
  selector: 'app-emart',
  imports: [MoneyInput, Card, Field, FormsModule],
  templateUrl: './emart.page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EmartPage {
  private readonly api = inject(ApiService);
  protected readonly fmt = fmt;
  protected readonly categories = ['Food', 'Snacks', 'Drinks', 'Personal care'];
  protected readonly products = signal<Product[]>([]);
  protected readonly page = signal(1);
  protected readonly lastPage = signal(1);
  protected readonly checkoutEnabled = signal<boolean | null>(null);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly editing = signal<Product | null>(null);
  protected readonly inputClass = 'h-10 w-full rounded-control border border-cr-line px-3 text-sm';
  protected form = this.newProduct();

  constructor() {
    this.load();
  }

  protected load(page = this.page()): void {
    this.error.set('');
    this.loading.set(true);
    this.api
      .envelope<Product[]>('emart/products', { page, per_page: 25 })
      .pipe(finalize(() => this.loading.set(false)))
      .subscribe({
        next: ({ data, meta }) => {
          this.products.set(data);
          this.page.set(Number(meta?.['page'] ?? 1));
          this.lastPage.set(Number(meta?.['last_page'] ?? 1));
          this.checkoutEnabled.set(meta?.['checkout_enabled'] === true);
        },
        error: (error: HttpErrorResponse) => this.fail(error, 'The catalog could not be loaded.'),
      });
  }

  protected edit(product: Product | null): void {
    this.editing.set(product);
    this.error.set('');
    this.notice.set('');
    this.form = product ? { ...product, barcode: product.barcode ?? '', price: product.price_cents / 100 } : this.newProduct();
  }

  protected save(): void {
    if (this.saving()) return;
    const product = this.editing();
    const { name, barcode, category, price, stock, active } = this.form;
    const payload = {
      name: name.trim(),
      barcode: barcode.trim() || null,
      category,
      price_cents: Math.round((price ?? 0) * 100),
      stock,
      active,
    };
    this.error.set('');
    this.notice.set('');
    this.saving.set(true);
    const request = product
      ? this.api.patch<Product>(`emart/products/${product.id}`, {
          ...payload,
          expected_stock: product.stock,
        })
      : this.api.post<Product>('emart/products', payload);

    request.pipe(finalize(() => this.saving.set(false))).subscribe({
      next: () => {
        this.edit(null);
        this.notice.set(product ? 'Product updated.' : 'Product added.');
        this.load(product ? this.page() : 1);
      },
      error: (error: HttpErrorResponse) => this.fail(error, 'The product could not be saved.'),
    });
  }

  private newProduct() {
    return {
      name: '',
      barcode: '',
      category: 'Food',
      price: null as number | null,
      stock: 0,
      active: true,
    };
  }

  private fail(error: HttpErrorResponse, fallback: string): void {
    this.error.set(error.error?.message ?? fallback);
  }
}
