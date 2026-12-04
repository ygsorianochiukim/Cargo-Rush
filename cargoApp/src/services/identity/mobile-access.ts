import type { Me } from '@/models/identity/identity.model';

export function usesEmployeePayroll(me: Me | null): boolean {
  return !!me && !['customer', 'trucker', 'trucker_driver'].includes(me.role);
}

export function hasFleetTrips(me: Me | null): boolean {
  return me?.role === 'driver' && me.has_fleet_trips === true;
}
