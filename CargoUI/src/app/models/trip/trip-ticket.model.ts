import { DeliveryStop, TripType } from './trip.model';

export interface TripTicket {
  issuer: {
    name: string | null;
    address: string | null;
    contact_phone: string | null;
    tin: string;
    contact_email: string | null;
    logo_url: string | null;
  };
  trip: {
    id: string;
    reference: string;
    status: string;
    dispatch_date: string | null;
    start_off_at: string | null;
    origin: string | null;
    destination: string | null;
    trip_type?: TripType;
    delivery_stops?: DeliveryStop[];
    route_legs: { segment: string; location: string; at: string | null; signee: string | null; dropoff: boolean }[];
    cargo: string | null;
    weight_kg: number | null;
    pieces: number | null;
    distance_km: number | null;
  };
  crew: {
    driver: string | null;
    licence_no: string | null;
    helper_1: string | null;
    helper_2: string | null;
    more_helpers: string[];
    partner: string | null;
  };
  vehicle: { plate: string | null; model: string | null; size: string | null; type: string | null };
  customer: { name: string | null; contact: string | null };
  allowance_cents: number | null;
  toll_cents: number | null;
  checklist: {
    section: string;
    items: { key: string; label: string; answer: 'yes' | 'no' | 'na' | null }[];
  }[];
  checked: { at: string | null; by: string | null; remarks: string | null };
}
