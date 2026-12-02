import { DashboardPage } from '@/pages/dashboard/dashboard.page';
import { useSession } from '@/services/identity/session';

export default function DriverTrips() {
  const { me } = useSession();
  return me?.role === 'driver' ? <DashboardPage tripsView /> : null;
}
