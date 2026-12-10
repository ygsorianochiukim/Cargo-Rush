import type { Me } from '@/models/identity/identity.model';

export function isCompanyAccount(me: Me | null): boolean {
  return me !== null && !['customer', 'trucker', 'trucker_driver'].includes(me.role);
}

export function usesEmployeePayroll(me: Me | null): boolean {
  return me?.can_access_payroll === true;
}

export function hasFleetTrips(me: Me | null): boolean {
  return me?.role === 'driver' && me.has_fleet_trips === true;
}
