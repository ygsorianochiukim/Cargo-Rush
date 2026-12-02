import { DriverPay } from '@/models/payroll/driver-pay.model';
import { api } from '@/services/shared/api.service';

export const driverPayService = {
  month(month: string): Promise<DriverPay> {
    return api.get<DriverPay>('me/driver-pay', { month });
  },
};
