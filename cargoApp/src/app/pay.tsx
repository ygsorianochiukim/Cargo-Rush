import { DriverPayPage } from '@/pages/driver-pay/driver-pay.page';
import { useSession } from '@/services/identity/session';

export default function Pay() {
  const { me } = useSession();
  return me?.role === 'driver' ? <DriverPayPage /> : null;
}
