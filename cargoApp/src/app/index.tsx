import { CustomerHomePage } from '@/pages/customer/customer-home.page';
import { DriverPayPage } from '@/pages/driver-pay/driver-pay.page';
import { MyTripsPage } from '@/pages/trucker/my-trips.page';
import { TruckerHomePage } from '@/pages/trucker/trucker-home.page';
import { hasFleetTrips } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

// Choose the home screen before any role-specific requests run.
export default function Home() {
  const { me } = useSession();

  if (me?.role === 'customer') return <CustomerHomePage />;
  if (me?.role === 'trucker') return <TruckerHomePage />;
  // A trucker's driver: the runs their trucker handed them, and nothing else.
  if (me?.role === 'trucker_driver') return <MyTripsPage crew />;
  return <DriverPayPage view="payslip" fleetDriver={hasFleetTrips(me)} />;
}
