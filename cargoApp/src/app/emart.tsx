import { EmartPage } from "@/pages/emart/emart.page";
import { useSession } from "@/services/identity/session";

export default function Emart() {
  const { me } = useSession();
  return me?.can_access_emart ? <EmartPage key={me.id} /> : null;
}
