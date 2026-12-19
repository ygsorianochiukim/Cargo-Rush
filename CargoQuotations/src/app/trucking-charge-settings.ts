import { HttpErrorResponse } from '@angular/common/http';
import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, input, OnChanges, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, FormRecord, ReactiveFormsModule, Validators } from '@angular/forms';
import { finalize } from 'rxjs';
import { QuotationSettingsApi, TruckingChargeField, TruckingChargeGroup } from './quotation-settings-api';
import { TruckingRateCardLink } from './trucking-rate-card-link';

@Component({
  selector: 'app-trucking-charge-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [NgTemplateOutlet, ReactiveFormsModule, TruckingRateCardLink],
  templateUrl: './trucking-charge-settings.html',
})
export class TruckingChargeSettings implements OnChanges {
  readonly groups = input.required<TruckingChargeGroup[]>();
  readonly accessError = output<HttpErrorResponse>();

  private readonly api = inject(QuotationSettingsApi);
  private readonly destroy = inject(DestroyRef);
  protected readonly current = signal<TruckingChargeGroup[]>([]);
  protected readonly sections = computed(() => this.current().map(group => {
    const byVehicle = new Map<string, TruckingChargeField[]>();
    for (const field of group.fields) {
      if (!field.truck_id) continue;
      if (!byVehicle.has(field.truck_id)) byVehicle.set(field.truck_id, []);
      byVehicle.get(field.truck_id)!.push(field);
    }
    return {
      title: group.title,
      fields: group.fields.filter(field => !field.truck_id),
      terms: group.terms.filter(term => !term.truck_id),
      vehicles: group.terms.flatMap(term => term.truck_id
        ? [{ ...term, fields: byVehicle.get(term.truck_id) ?? [] }] : []),
    };
  }));
  protected readonly form = new FormRecord<FormControl<number | null>>({});
  protected readonly saving = signal(false);
  protected readonly saved = signal(false);
  protected readonly error = signal('');

  ngOnChanges(): void {
    this.apply(this.groups(), true);
    this.saved.set(false);
  }

  protected isSample(field: TruckingChargeField): boolean {
    return field.value === null && field.sample != null && this.form.controls[field.id].pristine;
  }

  protected hasSamples(fields: TruckingChargeField[]): boolean {
    return fields.some(field => this.isSample(field));
  }

  protected acceptSamples(fields: TruckingChargeField[]): void {
    for (const field of fields) {
      if (this.isSample(field)) this.form.controls[field.id].markAsDirty();
    }
    this.saved.set(false);
    this.error.set('');
  }

  protected preview(fields: TruckingChargeField[]): string | null {
    if (!fields.some(field => this.isSample(field) || this.form.controls[field.id].dirty)) return null;
    const parts: string[] = [];
    for (const field of fields) {
      const control = this.form.controls[field.id];
      const value = control.value;
      if (control.invalid) return `Check the value for ${field.label} before saving.`;
      if (value === null) continue;
      switch (field.key) {
        case 'free_hours': parts.push(`${value} hours included`); break;
        case 'wait': parts.push(`₱${value}/hour`); break;
        case 'billable_hours': parts.push(`Up to ${value} billable hours`); break;
        case 'wait_hours': parts.push(`Demurrage at ${value} additional hours`); break;
        case 'demurrage': parts.push(`${value}% demurrage`); break;
        case 'new_hours': parts.push(`Extended wait at ${value} additional hours`); break;
        case 'new_rate': parts.push(`${value}% extended wait charge`); break;
        case 'cluster': parts.push(`₱${value} per stop in the same city or cluster`); break;
        case 'outer': parts.push(`₱${value} per stop in a nearby city`); break;
        default: parts.push(`${field.label} ${value}`);
      }
    }
    return parts.join(' · ') || 'Confirm rate before dispatch.';
  }

  protected save(): void {
    if (this.saving() || this.form.pristine) return;
    this.error.set('');
    this.saved.set(false);

    const values: Record<string, number | null> = {};
    for (const { fields } of this.current()) {
      for (const field of fields) {
        const control = this.form.controls[field.id];
        if (!control.dirty) continue;
        if (field.truck_id && control.value === null) {
          if (field.value !== null) values[field.id] = null;
          continue;
        }
        const scaled = (control.value ?? 0) * this.scale(field);
        const value = Math.round(scaled);
        if (control.invalid || !Number.isFinite(scaled) || Math.abs(scaled - value) > 0.000001) {
          this.error.set(`Enter a valid value for ${field.label}.`);
          return;
        }
        if (value !== field.value) values[field.id] = value;
      }
    }
    if (!Object.keys(values).length) {
      this.apply(this.current());
      return;
    }

    this.saving.set(true);
    this.api.saveTruckingCharges(values).pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => this.saving.set(false)),
    ).subscribe({
      next: (groups) => {
        this.apply(groups);
        this.saved.set(true);
      },
      error: (error: HttpErrorResponse) => {
        if ([401, 403, 419].includes(error.status)) this.accessError.emit(error);
        else this.error.set('Could not save the additional charges. Check the values and try again.');
      },
    });
  }

  protected limit(field: TruckingChargeField): number {
    if (field.unit === 'money') return 999999.99;
    return field.unit === 'percent' ? 100 : 100000;
  }

  protected scale(field: TruckingChargeField): number {
    return field.unit === 'count' ? 1 : 100;
  }

  private apply(groups: TruckingChargeGroup[], preserveDrafts = false): void {
    const active = new Set<string>();
    for (const { fields } of groups) {
      for (const field of fields) {
        active.add(field.id);
        // Examples are pristine until edited or accepted for this vehicle and charge group.
        const initial = field.value ?? field.sample;
        const amount = initial == null ? null : initial / this.scale(field);
        const existing = this.form.controls[field.id];
        if (!existing) {
          const validators = [Validators.min(0), Validators.max(this.limit(field))];
          if (!field.truck_id) validators.push(Validators.required);
          this.form.registerControl(field.id, new FormControl(amount, validators));
        } else if (!preserveDrafts || existing.pristine) {
          existing.reset(amount, { onlySelf: true, emitEvent: false });
        }
      }
    }
    for (const key of Object.keys(this.form.controls)) {
      if (!active.has(key)) this.form.removeControl(key);
    }
    this.form.updateValueAndValidity();
    if (!Object.values(this.form.controls).some(control => control.dirty)) this.form.markAsPristine();
    this.current.set(groups);
  }
}
