import { computed, inject, signal } from '@angular/core';

import { TruckCategory, TruckSize } from '../../models/pricing/pricing.model';
import { TruckOwner } from '../../models/trucker/trucker.model';
import { Vehicle } from '../../models/vehicle/vehicle.model';
import { RecordSpec, statusOptions } from '../../shared/record-form-spec';
import { DriverService } from '../driver/driver.service';
import { RateCardService } from '../pricing/pricing.service';
import { pagedOptions } from '../shared/all-pages';
import { VehicleService } from './vehicle.service';

function isHired(values: Record<string, unknown>): boolean {
  return values['arrangement'] !== 'owned' && values['arrangement'] != null;
}

function toCents(value: number | null): number | null {
  return value === null ? null : Math.round(value * 100);
}

function sharesRevenue(values: Record<string, unknown>): boolean {
  return values['arrangement'] === 'rented_share' || values['arrangement'] === 'subcontracted';
}

const rentDays = Array.from({ length: 31 }, (_, index) => {
  const day = String(index + 1);
  return { value: day, label: `Day ${day}` };
});

export function vehicleSpec(owners: () => TruckOwner[] | null): RecordSpec<Vehicle> {
  const vehicles = inject(VehicleService);
  const drivers = inject(DriverService);
  const rateCard = inject(RateCardService);

  const roster = pagedOptions((query) => drivers.options(query), (d) => d.name);

  const partners = computed(() => (owners() ?? []).map((owner) => ({
    value: owner.id,
    label: [owner.name, owner.business_name, owner.phone].filter(Boolean).join(' · '),
  })));

  const types = signal<TruckCategory[]>([]);
  rateCard.truckCategories().subscribe({
    next: ({ data }) => types.set(data),
    error: () => types.set([]),
  });

  const sizes = signal<TruckSize[]>([]);
  rateCard.truckSizes().subscribe({
    next: ({ data }) => sizes.set(data),
    error: () => sizes.set([]),
  });

  return {
    noun: 'vehicle',
    icon: 'fleet',

    fields: [
      { key: 'plate', label: 'Plate number', kind: 'text', required: true, placeholder: 'NCR 4412' },
      { key: 'model', label: 'Model', kind: 'text', required: true, placeholder: 'Isuzu Elf 4W' },
      {
        key: 'registration_no',
        label: 'Registration number',
        kind: 'text',
        required: true,
        placeholder: 'LTO-2024-44120',
      },
      { key: 'capacity_kg', label: 'Capacity (kg)', kind: 'number', required: true, min: 0, max: 60000 },
      {
        key: 'truck_category_id',
        label: 'Primary truck category',
        kind: 'select',
        options: (current) => types()
          .filter((type) => type.status === 'active' || type.id === current)
          .map((type) => ({ value: type.id, label: type.name })),
      },
      {
        key: 'truck_size_id',
        label: 'Primary truck size',
        kind: 'select',
        options: (current) => sizes()
          .filter((size) => size.status === 'active' || size.id === current)
          .map((size) => ({ value: size.id, label: `${size.name} · ${size.cbm} cbm` })),
      },
      {
        key: 'multiple_categories', label: 'Truck configuration', kind: 'checkbox',
        placeholder: 'Use a second category and size', wide: true,
      },
      {
        key: 'chiller_category', label: 'Secondary truck category', kind: 'select',
        showWhen: (values) => values['multiple_categories'] === true, required: true,
        options: (current, values) => types().filter((type) => type.id !== values?.['truck_category_id']
          && (type.status === 'active' || type.id === current))
          .map((type) => ({ value: type.id, label: type.name })),
      },
      {
        key: 'chiller_size', label: 'Secondary truck size', kind: 'select',
        showWhen: (values) => values['multiple_categories'] === true, required: true,
        options: (current) => sizes().filter((size) => size.status === 'active' || size.id === current)
          .map((size) => ({ value: size.id, label: `${size.name} · ${size.cbm} cbm` })),
      },
      { key: 'odometer_km', label: 'Odometer (km)', kind: 'number', min: 0 },
      {
        key: 'next_service_km',
        label: 'Next service at (km, optional)',
        kind: 'number',
        blank: '',
        min: 0,
      },
      {
        key: 'driver_id',
        label: 'Assigned driver (optional)',
        kind: 'select',
        options: roster,
      },
      {
        key: 'status',
        label: 'Status',
        kind: 'select',
        options: statusOptions(['available', 'active', 'maintenance', 'inactive']),
      },

      {
        key: 'arrangement',
        label: 'Arrangement',
        kind: 'select',
        options: (initialValue) =>
          [
            { value: 'owned', label: 'Owned by the fleet' },
            { value: 'rented', label: 'Rented — flat monthly fee' },
            { value: 'rented_share', label: 'Rented — share of what it earns' },
            { value: 'subcontracted', label: 'Sub-contracted' },
          ].filter(({ value }) => value !== 'rented_share' || value === initialValue),
      },
      {
        key: 'wheels',
        label: 'Wheels',
        kind: 'number',
        blank: '',
        min: 4,
        max: 22,
        showWhen: (values) => isHired(values),
        hint: '10 sets the truck size to 10 Wheeler when it is empty.',
      },
      {
        key: 'owner_name',
        label: 'Owner',
        kind: 'text',
        showWhen: (values) => values['arrangement'] === 'rented',
        hint: 'Who the fleet pays the rent to.',
      },
      {
        key: 'owner_contact',
        label: 'Owner contact',
        kind: 'text',
        showWhen: (values) => values['arrangement'] === 'rented',
      },
      {
        key: 'rent_cents',
        label: 'Monthly rent (₱, optional)',
        kind: 'money',
        blank: '',
        min: 0,
        showWhen: (values) => values['arrangement'] === 'rented',
        hint: 'Leave blank to save the truck without creating a rent payable.',
      },
      {
        key: 'rent_due_day',
        label: 'Monthly payment day',
        kind: 'select',
        options: () => rentDays,
        showWhen: (values) => values['arrangement'] === 'rented',
        hint: 'Defaults to month end. In shorter months, rent is due on the last day.',
      },
      {
        key: 'share_bp',
        label: 'Fleet keeps (%)',
        kind: 'number',
        min: 0,
        max: 50,
        showWhen: (values) => sharesRevenue(values),
        hint: '15 for a rented ten-wheeler, 12 for a sub-contractor.',
      },
      {
        key: 'owner_trucker_id',
        label: 'Truck owner',
        kind: 'select',
        options: (initial) => {
          const options = partners();
          return typeof initial === 'string' && initial !== '' && !options.some((option) => option.value === initial)
            ? [{ value: initial, label: 'Current owner' }, ...options]
            : options;
        },
        hint: (values) => sharesRevenue(values)
          ? 'Required for revenue sharing. Add missing records under Owners.'
          : 'Optional. Add missing records under Owners.',
      },
    ],

    title: (vehicle) => vehicle.plate,

    toForm: (vehicle) => ({
      plate: vehicle.plate,
      model: vehicle.model,
      registration_no: vehicle.registration_no,
      capacity_kg: vehicle.capacity_kg,
      truck_category_id: vehicle.truck_category_id ?? '',
      truck_size_id: vehicle.truck_size_id ?? '',
      multiple_categories: !!vehicle.chiller_profile,
      chiller_size: vehicle.chiller_profile?.truck_size_id ?? '',
      chiller_category: vehicle.chiller_profile?.truck_category_id ?? '',
      odometer_km: vehicle.odometer_km,
      next_service_km: vehicle.next_service_km || '',
      driver_id: vehicle.driver_id ?? '',
      status: vehicle.status,
      arrangement: vehicle.arrangement ?? 'owned',
      wheels: vehicle.wheels ?? '',
      owner_name: vehicle.owner_name ?? '',
      owner_contact: vehicle.owner_contact ?? '',
      rent_cents: vehicle.rent_cents === null ? '' : vehicle.rent_cents / 100,
      rent_due_day: vehicle.rent_due_day == null ? '' : String(vehicle.rent_due_day),
      share_bp: vehicle.share_bp === null ? '' : vehicle.share_bp / 100,
      owner_trucker_id: vehicle.owner_trucker_id ?? '',
    }),

    toPayload: (values) => {
      const arrangement = (values['arrangement'] || 'owned') as string;
      const hired = arrangement !== 'owned';
      const shares = arrangement === 'rented_share' || arrangement === 'subcontracted';
      const rents = arrangement === 'rented';

      const number = (key: string): number | null =>
        values[key] === '' || values[key] == null ? null : Number(values[key]);

      return {
        plate: values['plate'],
        model: values['model'],
        registration_no: values['registration_no'],
        capacity_kg: Number(values['capacity_kg'] ?? 0),
        truck_category_id: values['truck_category_id'] || null,
        truck_size_id: values['truck_size_id'] || null,
        chiller_profile: values['multiple_categories'] === true ? {
          truck_size_id: values['chiller_size'],
          truck_category_id: values['chiller_category'] || null,
        } : null,
        odometer_km: Number(values['odometer_km'] ?? 0),
        next_service_km: Number(values['next_service_km'] ?? 0),
        driver_id: values['driver_id'] || null,
        status: values['status'] || 'available',

        arrangement: arrangement as never,

        wheels: hired ? number('wheels') : null,
        owner_name: rents ? values['owner_name'] || null : null,
        owner_contact: rents ? values['owner_contact'] || null : null,

        rent_cents: rents ? toCents(number('rent_cents')) : null,
        rent_due_day: rents ? number('rent_due_day') : null,
        share_bp: shares ? toCents(number('share_bp')) : null,
        owner_trucker_id: values['owner_trucker_id'] || null,
      };
    },

    save: (payload, id) =>
      id ? vehicles.update(id, payload as never) : vehicles.create(payload as never),

    remove: (id) => vehicles.remove(id),
  };
}
