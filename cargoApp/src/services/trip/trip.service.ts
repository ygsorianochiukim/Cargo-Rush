import { ProofOfDelivery, ProofPhoto } from '@/models/delivery/delivery.model';
import type { TripCutoffMonth } from '@/models/payroll/driver-pay.model';
import { proofForm } from '../delivery/delivery.service';
import {
  AssignedTrip,
  CargoDetail,
  CurrentTrip,
  DispatchAnswer,
  DispatchChecklistSection,
  Trip,
} from '@/models/trip/trip.model';

import { api } from '../shared/api.service';
import { appendPhoto } from '../shared/form-file';

/**
 * The signed-in crew member's own work.
 *
 * These endpoints take no id — they are scoped to whoever is holding the
 * handset, so one driver cannot read another's run by changing a number.
 */
export const tripService = {
  tripCutoffs(month: string | null): Promise<TripCutoffMonth> {
    return api.get<TripCutoffMonth>('me/trip-cutoffs', month ? { month } : undefined);
  },

  helperAssignments(): Promise<AssignedTrip[]> {
    return api.get<AssignedTrip[]>('me/helper-trips');
  },

  driverAssignments(): Promise<AssignedTrip[]> {
    return api.get<AssignedTrip[]>('trips/assignments');
  },

  async completedTrips(helper: boolean, page: number, perPage: number) {
    const path = helper ? 'me/helper-trips' : 'trips/assignments';
    const { data, meta } = await api.envelope<AssignedTrip[]>(path, {
      status: 'delivered', page, per_page: perPage,
    });
    // Older servers ignore the status filter and return open assignments.
    const trips = data.filter(trip => trip.status === 'delivered');
    const total = trips.length === data.length ? Number(meta?.total ?? trips.length) : trips.length;
    return { trips, page, pages: Math.max(1, Math.ceil(total / perPage)), total };
  },

  /** The trip they are on right now. Null when they are between runs. */
  async current(): Promise<CurrentTrip | null> {
    const response = await api.envelope<CurrentTrip>('trips/current');

    // A 204 comes back with no body: no current trip is an answer, not a gap.
    return response.data ?? null;
  },

  /** Assigned work that has not started. */
  pending(): Promise<Trip[]> {
    return api.get<Trip[]>('trips/pending');
  },

  /** Work booked for a later day. */
  upcoming(): Promise<Trip[]> {
    return api.get<Trip[]>('trips/upcoming');
  },

  /** Cargo Details for the current run. Null when there is no run. */
  async cargo(): Promise<CargoDetail | null> {
    const response = await api.envelope<CargoDetail>('trips/cargo');

    return response.data ?? null;
  },

  find(id: string): Promise<Trip> {
    return api.get<Trip>(`trips/${id}`);
  },

  /** Leaving the depot. This is what opens the dispatch record. */
  dispatch(id: string, location: string): Promise<Trip> {
    return api.post<Trip>(`trips/${id}/dispatch`, { location });
  },

  /**
   * Leaving on a run: pending → in transit, which opens the dispatch record.
   *
   * This one names a trip, because a driver can have several waiting and has
   * to say which they are leaving on. The API checks it is theirs before it
   * acts, so the id being in the URL is not the app's problem to police.
   *
   * `location` is where they are departing from. Omitted when the handset has
   * no fix yet — the API falls back to the booked pickup place rather than
   * refusing to open the record.
   */
  async start(id: string, odometerPhoto: ProofPhoto, location?: string): Promise<Trip> {
    const body = new FormData();
    await appendPhoto(body, 'odometer_photo', odometerPhoto);
    if (location) body.append('location', location);

    return api.postForm<Trip>(`trips/${id}/start`, body);
  },

  /**
   * Hand the current run over: in transit → delivered, with the proof.
   *
   * Multipart rather than JSON, because the proof is a photograph. The
   * reference the driver used to have to type is the API's to assign.
   *
   * The API checks the expected trip ID against the driver's current trip.
   */
  async deliver(tripId: string, proof: ProofOfDelivery, odometerPhoto: ProofPhoto): Promise<Trip> {
    const body = await proofForm(proof);
    body.append('trip_id', tripId);
    await appendPhoto(body, 'end_odometer_photo', odometerPhoto);
    return api.postForm<Trip>('trips/current/deliver', body);
  },

  /** The dispatch checklist's lines — from the API, so the keys never drift. */
  dispatchChecklist(): Promise<DispatchChecklistSection[]> {
    return api.get<DispatchChecklistSection[]>('trips/dispatch-checklist');
  },

  /** Answer it for one of their runs. Answering again replaces the last answers. */
  answerDispatchChecklist(
    tripId: string,
    answers: Record<string, DispatchAnswer>,
    remarks: string | null,
  ): Promise<Trip> {
    return api.post<Trip>(`trips/${tripId}/dispatch-checklist`, { answers, remarks });
  },
};
