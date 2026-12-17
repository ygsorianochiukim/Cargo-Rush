import { StoreManagementPage } from '@/pages/stores/store-management.page';
import { useSession } from '@/services/identity/session';

export default function Stores() {
  const { me } = useSession();
  return me?.can_manage_delivery_stores ? <StoreManagementPage key={me.id} /> : null;
}
