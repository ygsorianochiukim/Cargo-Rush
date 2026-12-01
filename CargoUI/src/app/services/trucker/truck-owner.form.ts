import { inject } from '@angular/core';

import { TruckOwner } from '../../models/trucker/trucker.model';
import { RecordSpec } from '../../shared/record-form-spec';
import { TruckerService } from './trucker.service';

export function truckOwnerSpec(): RecordSpec<TruckOwner> {
  const truckers = inject(TruckerService);

  return {
    noun: 'truck owner',
    icon: 'fleet',
    title: (owner) => owner.name,
    fields: [
      { key: 'name', label: 'Owner name', kind: 'text', required: true, wide: true },
      { key: 'business_name', label: 'Business name', kind: 'text' },
      { key: 'phone', label: 'Contact number', kind: 'text', required: true },
    ],
    toPayload: (values) => values,
    save: (values) => truckers.createOwner(values),
  };
}
