import { CustomerHomePage } from '@/pages/customer/customer-home.page';
import { DashboardPage } from '@/pages/dashboard/dashboard.page';
import { DriverPayPage } from '@/pages/driver-pay/driver-pay.page';
import { MorePage } from '@/pages/more/more.page';
import { MyTripsPage } from '@/pages/trucker/my-trips.page';
import { TruckerHomePage } from '@/pages/trucker/trucker-home.page';
import { hasFleetTrips, usesEmployeePayroll } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

// Choose the home screen before any role-specific requests run.
export default function Home() {
  const { me } = useSession();

  if (me?.role === 'customer') return <CustomerHomePage />;
  if (me?.role === 'trucker') return <TruckerHomePage />;
  // A trucker's driver: the runs their trucker handed them, and nothing else.
  if (me?.role === 'trucker_driver') return <MyTripsPage crew />;
  if (me?.role === 'administrator') return <MorePage title="Account" />;
  const fleetDriver = hasFleetTrips(me);
  if (usesEmployeePayroll(me)) return <DriverPayPage view="payslip" fleetDriver={fleetDriver} />;
  if (fleetDriver) return <DashboardPage tripsView />;
  return me ? <MorePage title="Account" /> : null;
}
