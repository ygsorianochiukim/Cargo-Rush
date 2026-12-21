import { StoreManagementPage } from '@/pages/stores/store-management.page';
import { useSession } from '@/services/identity/session';

export default function Stores() {
  const { me } = useSession();
  if (me?.can_manage_delivery_stores) return <StoreManagementPage key={me.id} />;
  if (me?.can_capture_delivery_branches) return <StoreManagementPage key={me.id} captureOnly />;
  return null;
}
