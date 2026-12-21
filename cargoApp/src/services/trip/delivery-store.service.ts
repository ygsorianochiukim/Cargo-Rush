import type { ProofPhoto } from '@/models/delivery/delivery.model';
import type { GeoPoint } from '@/models/geo/geo.model';
import { api, apiBaseUrl } from '@/services/shared/api.service';
import { appendPhoto } from '@/services/shared/form-file';

const PATH = 'mobile/delivery-stores';
export const STORE_PAGE_SIZE = 25;

export interface DeliveryStore {
  id: string;
  store_number: string | null;
  name: string | null;
  address: string | null;
  status: 'active' | 'inactive';
  latitude: number | null;
  longitude: number | null;
  has_photo: boolean;
}

export const deliveryStoreService = {
  async list(storeNumber: string, page: number) {
    const { data, meta } = await api.envelope<DeliveryStore[]>(PATH, {
      store_number: storeNumber,
      page,
      per_page: STORE_PAGE_SIZE,
    });
    return { stores: data, total: Number(meta?.total ?? data.length) };
  },

  async create(storeNumber: string, name: string, address: string, pin: GeoPoint, photo: ProofPhoto) {
    const body = await photoForm(pin, photo);
    body.append('store_number', storeNumber);
    if (name) body.append('name', name);
    if (address) body.append('address', address);

    return api.postForm<DeliveryStore>(PATH, body);
  },

  updateLocation(id: string, pin: GeoPoint) {
    return api.patch<DeliveryStore>(`${PATH}/${id}/location`, { latitude: pin.lat, longitude: pin.lng });
  },

  attachPhoto(id: string, pin: GeoPoint, photo: ProofPhoto) {
    return api.postForm<DeliveryStore>(`${PATH}/${id}/photo`, photoForm(pin, photo));
  },

  captureBranch(id: string, pin: GeoPoint | null, photo: ProofPhoto | null) {
    return api.postForm<DeliveryStore>(`${PATH}/${id}/capture`, photoForm(pin, photo));
  },

  photoSource(id: string) {
    return {
      uri: `${apiBaseUrl}/api/v1/${PATH}/${id}/photo`,
      headers: { Authorization: `Bearer ${api.token}` },
    };
  },
};

async function photoForm(pin: GeoPoint | null, photo: ProofPhoto | null) {
  const body = new FormData();
  if (pin) {
    body.append('latitude', String(pin.lat));
    body.append('longitude', String(pin.lng));
  }
  if (photo) await appendPhoto(body, 'photo', photo);
  return body;
}
