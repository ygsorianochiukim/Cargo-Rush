import { inject } from '@angular/core';

import { TruckOwner } from '../../models/trucker/trucker.model';
import { RecordSpec } from '../../shared/record-form-spec';
import { TruckerService } from './trucker.service';

export function truckOwnerSpec(emailsOnly = false): RecordSpec<TruckOwner> {
  const truckers = inject(TruckerService);

  return {
    noun: emailsOnly ? 'owner email settings' : 'truck owner',
    icon: 'fleet',
    title: (owner) => owner.name,
    toForm: (owner) => ({ ...owner }),
    fields: [
      { key: 'name', label: 'Owner name', kind: 'text', required: true, wide: true, showWhen: () => !emailsOnly },
      { key: 'business_name', label: 'Business name', kind: 'text', showWhen: () => !emailsOnly },
      { key: 'phone', label: 'Contact number', kind: 'text', showWhen: () => !emailsOnly },
      { key: 'trip_ticket_email', label: 'Trip ticket email', kind: 'email', hint: 'Receives a PDF when you click Print on a trip ticket.' },
      { key: 'billing_email', label: 'Billing email', kind: 'email', hint: 'Receives the Statement of Account on the billing date.' },
    ],
    toPayload: (values) => emailsOnly
      ? { trip_ticket_email: values['trip_ticket_email'], billing_email: values['billing_email'] }
      : values,
    save: (values, id) => id ? truckers.updateOwner(id, values) : truckers.createOwner(values),
  };
}
