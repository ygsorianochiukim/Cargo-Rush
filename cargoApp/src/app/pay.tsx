import { DriverPayPage } from '@/pages/driver-pay/driver-pay.page';
import { hasFleetTrips, usesEmployeePayroll } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

export default function Pay() {
  const { me } = useSession();
  return usesEmployeePayroll(me) ? <DriverPayPage view="history" fleetDriver={hasFleetTrips(me)} /> : null;
}
