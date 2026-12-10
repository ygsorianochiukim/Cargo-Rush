import { DriverPayPage, PayrollLinkRequired } from '@/pages/driver-pay/driver-pay.page';
import { hasFleetTrips, isCompanyAccount, usesEmployeePayroll } from '@/services/identity/mobile-access';
import { useSession } from '@/services/identity/session';

export default function Payslip() {
  const { me } = useSession();
  if (!isCompanyAccount(me)) return null;
  return usesEmployeePayroll(me)
    ? <DriverPayPage view="payslip" fleetDriver={hasFleetTrips(me)} />
    : <PayrollLinkRequired view="payslip" />;
}
