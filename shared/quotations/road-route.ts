export interface RoutePoint {
  lat: number;
  lng: number;
}

export interface MeasuredRoadRoute {
  metres: number;
  path: RoutePoint[];
  source: 'truck' | 'driving';
}

export function routeFareCents(metres: number, centsPerKilometre: number): number {
  return Math.round(metres * centsPerKilometre / 1000);
}

export async function drivingRoadRoute(
  Route: typeof google.maps.routes.Route, stops: RoutePoint[],
): Promise<MeasuredRoadRoute> {
  const { routes } = await Route.computeRoutes({
    origin: stops[0],
    intermediates: stops.slice(1, -1).map((location) => ({ location, vehicleStopover: true })),
    destination: stops[stops.length - 1],
    travelMode: 'DRIVING',
    routingPreference: 'TRAFFIC_UNAWARE',
    fields: ['distanceMeters', 'path'],
  });
  const route = routes?.[0];
  if (!route?.distanceMeters || !Number.isFinite(route.distanceMeters) || route.distanceMeters < 0) {
    throw new Error('The routing service could not measure this route.');
  }
  return {
    metres: route.distanceMeters,
    path: (route.path ?? []).map(({ lat, lng }) => ({ lat, lng })),
    source: 'driving',
  };
}
