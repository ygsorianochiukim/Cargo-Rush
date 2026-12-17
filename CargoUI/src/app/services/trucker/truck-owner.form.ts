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
      {
        key: 'name', label: 'Owner name', kind: 'text', required: true, wide: true, showWhen: () => !emailsOnly,
        hint: (_, editing) => editing ? '' : 'Use the full name. The Owners app username is created from the first initial and surname.',
      },
      { key: 'business_name', label: 'Business name', kind: 'text', showWhen: () => !emailsOnly },
      { key: 'phone', label: 'Contact number', kind: 'text', showWhen: () => !emailsOnly },
      { key: 'trip_ticket_email', label: 'Trip ticket email', kind: 'email', hint: 'Receives a PDF when you click Print on a trip ticket.' },
      { key: 'trip_ticket_cc_email', label: 'Trip ticket CC', kind: 'email' },
      { key: 'billing_email', label: 'Billing email', kind: 'email', hint: 'Receives the Statement of Account on the billing date.' },
      { key: 'billing_cc_email', label: 'Billing CC', kind: 'email' },
    ],
    toPayload: (values) => emailsOnly
      ? {
          trip_ticket_email: values['trip_ticket_email'],
          trip_ticket_cc_email: values['trip_ticket_cc_email'],
          billing_email: values['billing_email'],
          billing_cc_email: values['billing_cc_email'],
        }
      : values,
    save: (values, id) => id ? truckers.updateOwner(id, values) : truckers.createOwner(values),
  };
}
