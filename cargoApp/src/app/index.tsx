import { CustomerHomePage } from '@/pages/customer/customer-home.page';
import { AssignedTripsPage } from '@/pages/dashboard/assigned-trips.page';
import { Screen } from '@/components/screen';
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
  if (me?.role === 'administrator') return <Screen title="Home" brand />;
  if (me?.can_view_helper_trips || hasFleetTrips(me)) {
    return <AssignedTripsPage helper={!!me?.can_view_helper_trips} />;
  }
  return me ? <Screen title="Home" brand /> : null;
}
