import { inject } from '@angular/core';

import { FuelRecord } from '../../models/fuel/fuel.model';
import { RecordSpec, statusOptions } from '../../shared/record-form-spec';
import { PaymentSourceService } from '../accounting/payment-source.service';
import { DriverService } from '../driver/driver.service';
import { pagedOptions } from '../shared/all-pages';
import { VehicleService } from '../vehicle/vehicle.service';
import { FuelService } from './fuel.service';

export function fuelSpec(): RecordSpec<FuelRecord> {
  const fuel = inject(FuelService);
  const drivers = inject(DriverService);
  const vehicles = inject(VehicleService);
  const sources = inject(PaymentSourceService);

  const roster = pagedOptions((query) => drivers.options(query), (d) => d.name);
  const fleet = pagedOptions((query) => vehicles.list(query), (v) => `${v.plate} — ${v.model}`);
  const wallets: { value: string; label: string }[] = [];

  sources.options().subscribe((rows) => {
    wallets.length = 0;
    wallets.push(...rows);
  });

  return {
    noun: 'fuel record',
    icon: 'fuel',

    fields: [
      { key: 'vehicle_id', label: 'Vehicle', kind: 'select', required: true, options: fleet },
      { key: 'driver_id', label: 'Driver', kind: 'select', options: roster },
      { key: 'litres', label: 'Litres', kind: 'number', required: true, min: 0, max: 2000 },
      { key: 'amount', label: 'Amount (₱)', kind: 'money', required: true },
      {
        key: 'paid_by_owner',
        label: 'Fuel payment',
        kind: 'checkbox',
        placeholder: 'Paid by owner (exclude from deductions)',
      },
      {
        key: 'payment_source_id',
        label: 'Paid with',
        kind: 'select',
        options: () => wallets,
        showWhen: (values) => !values['paid_by_owner'],
      },
      {
        key: 'odometer_km',
        label: 'Odometer (km)',
        kind: 'number',
        required: true,
        min: 0,
      },
      { key: 'receipt_no', label: 'Receipt number', kind: 'text', required: true, placeholder: 'RC-99120' },
      { key: 'logged_at', label: 'Filled at', kind: 'datetime', required: true },
      {
        key: 'status',
        label: 'Status',
        kind: 'select',
        options: statusOptions(['active', 'pending', 'cancelled']),
      },
    ],

    title: (record) => `${record.receipt_no} · ${record.vehicle_plate ?? 'unassigned'}`,

    toForm: (record) => ({
      vehicle_id: record.vehicle_id ?? '',
      driver_id: record.driver_id ?? '',
      litres: record.litres,
      amount: record.amount_cents / 100,
      paid_by_owner: record.paid_by_owner ?? false,
      payment_source_id: record.payment_source_id ?? '',
      odometer_km: record.odometer_km,
      receipt_no: record.receipt_no,
      logged_at: record.logged_at?.slice(0, 16) ?? '',
      status: record.status,
    }),

    toPayload: (values) => ({
      vehicle_id: values['vehicle_id'],
      driver_id: values['driver_id'] || null,
      paid_by_owner: !!values['paid_by_owner'],
      payment_source_id: values['paid_by_owner'] ? null : values['payment_source_id'] || null,
      litres: Number(values['litres'] ?? 0),
      amount_cents: Math.round(Number(values['amount'] ?? 0) * 100),
      currency: 'PHP',
      odometer_km: Number(values['odometer_km'] ?? 0),
      receipt_no: values['receipt_no'],
      logged_at: new Date(String(values['logged_at'])).toISOString(),
      status: values['status'] || 'active',
    }),

    save: (payload, id) => (id ? fuel.update(id, payload as never) : fuel.create(payload as never)),

    remove: (id) => fuel.remove(id),
  };
}
