import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  effect,
  inject,
  linkedSignal,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { CdkDrag, CdkDragHandle, CdkDropList, moveItemInArray } from '@angular/cdk/drag-drop';
import { HttpErrorResponse } from '@angular/common/http';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router } from '@angular/router';
import { catchError, debounceTime, distinctUntilChanged, map, of, startWith, switchMap } from 'rxjs';
import estimateTerms from '../../../../CargoApi/resources/data/estimate-terms.json';

import { MoneyInput } from './money-input';
import { Customer } from '../models/customer/customer.model';
import { CrewOption } from '../models/driver/driver.model';
import { CustomerService } from '../services/customer/customer.service';
import { PricingZone, QuoteBreakdown, QuoteRequest, TruckCategory, canPinPricingZone, pricingZonesForClass } from '../models/pricing/pricing.model';
import { IdentityService } from '../services/identity/identity.service';
import { PricingService, RateCardService } from '../services/pricing/pricing.service';
import { fmt } from './format';
import { StatusValue } from '../models/shared/status.model';
import { DeliveryStop, TRIP_TYPE_LABELS, Trip, TripAnalysisDraft, TripFuelSuggestion, TripPayload, TripPaymentStatus, TripType } from '../models/trip/trip.model';
import { Vehicle } from '../models/vehicle/vehicle.model';
import { DriverService } from '../services/driver/driver.service';
import { allPages } from '../services/shared/all-pages';
import { DeliveryStoreService } from '../services/trip/delivery-store.service';
import { TripService } from '../services/trip/trip.service';
import { VehicleService } from '../services/vehicle/vehicle.service';
import { statusLabel } from './status';
import { TripLocation } from '../models/geo/geo.model';
import { Field } from './field';
import { Icon } from './icon';
import { HelperPicker } from './helper-picker';
import { SearchPicker } from './search-picker';
import { LocationField } from './location-field';
import { Modal } from './modal';
import { TripDialog } from './trip-dialog';
import { TripCostsPanel } from './trip-costs';
import { TripHistory } from './trip-history';
import { TripAnalyzerPanel } from './trip-analyzer';

const BLANK_LOCATION: TripLocation = { place: '', lat: null, lng: null };
const CARGO_CATEGORY_LIMIT = 5;

interface RateDestination {
  id: string;
  label: string;
  origin?: string;
  oneWayKm: number;
  rates: { id: string; label: string }[];
}

function straightLineMetres(lat1: number, lng1: number, lat2: number, lng2: number): number {
  const rad = (deg: number) => (deg * Math.PI) / 180;
  const dLat = rad(lat2 - lat1);
  const dLng = rad(lng2 - lng1);
  const a =
    Math.sin(dLat / 2) ** 2 + Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(dLng / 2) ** 2;

  return Math.round(6_371_000 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
}

const NEW_CUSTOMER = '__new__';
const DEFAULT_RATE = '__default__';

const STATUSES: StatusValue[] = ['scheduled', 'assigned', 'pending', 'in_transit', 'delivered', 'cancelled'];
@Component({
  selector: 'app-trip-form',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CdkDrag, CdkDragHandle, CdkDropList, MoneyInput, Modal, Field, HelperPicker, SearchPicker, Icon, LocationField, ReactiveFormsModule, TripCostsPanel, TripHistory, TripAnalyzerPanel],
  styles: `
    .stop-row.cdk-drag-preview {
      background: var(--color-cr-surface);
      border-radius: 8px;
      box-shadow: 0 4px 16px #163d6526;
      outline: 1px solid var(--color-cr-blue);
    }
    .stop-row.cdk-drag-placeholder { opacity: .25; background: var(--color-cr-tint); }
    @media (prefers-reduced-motion: no-preference) {
      .cdk-drop-list-dragging .stop-row:not(.cdk-drag-placeholder),
      .stop-row.cdk-drag-animating { transition: transform 150ms ease-out; }
    }
  `,
  template: `
    <app-modal
      [(open)]="open"
      [title]="editing() ? 'Edit trip' : 'New trip'"
      [subtitle]="editing() ? trip()!.reference : 'Create a trip and assign a driver and vehicle'"
      icon="route"
      size="lg"
      [locked]="saving()"
      (closed)="reset()"
    >
      <form [formGroup]="form" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        @if (billed()) {
          <p
            class="rounded-control bg-cr-tint px-3 py-2 text-[12px] text-cr-ink-muted sm:col-span-2"
          >
            You can edit this delivered trip. Changes to the customer, vehicle or price update
            the trip income, invoice and any trucker settlement.
            @if (paidSome()) {
              It has payments, so it stays delivered.
            } @else {
              Changing the status takes it off the books and cancels its invoice until it is
              delivered again.
            }
          </p>
        }

        <app-field
          label="Customer"
          class="sm:col-span-2"
          [hint]="
            addingCustomer()
              ? 'Saved to Customer Management together with this trip.'
              : 'Not on the list? Choose “Add a new customer”.'
          "
        >
          <select formControlName="customer_id" [class]="inputClass">
            <option value="">No customer</option>
            @for (c of customers(); track c.id) {
              <option [value]="c.id">{{ c.name }}</option>
            }
            <option [value]="NEW_CUSTOMER">+ Add a new customer…</option>
          </select>
        </app-field>

        @if (ratesCustomerId() && (canPrice() || !manuallyPriced()) && (!customerRates()?.card || customerHasNoRates())) {
          <section aria-label="Customer rate card" class="sm:col-span-2">
            @if (customerHasNoRates()) {
              <p class="cr-meta">{{ canPrice() ? 'This customer has no active rates. Enter the agreed price below.' : 'This customer has no active rates. Ask a pricing manager to add a rate or enter the agreed price.' }}</p>
            } @else if (customerRates()?.failed) {
              <p class="cr-meta" role="alert">Could not load customer rates.
                <button type="button" class="font-semibold text-cr-blue hover:underline" (click)="reloadCustomerRates()">Retry</button>
              </p>
            } @else {
              <p class="cr-meta" role="status">Loading customer rates…</p>
            }
          </section>
        }

        @if (addingCustomer()) {
          <div
            class="grid grid-cols-1 gap-4 rounded-control border border-cr-line px-3 py-3 sm:col-span-2 sm:grid-cols-2"
          >
            <app-field label="Customer name" required [error]="errorFor('new_customer_name')">
              <input
                formControlName="new_customer_name"
                [class]="inputClass"
                placeholder="e.g. Gaisano Mall"
              />
            </app-field>
            <app-field label="Contact" required [error]="errorFor('new_customer_contact')">
              <input
                formControlName="new_customer_contact"
                [class]="inputClass"
                placeholder="Phone or email"
              />
            </app-field>
            <app-field label="Address" class="sm:col-span-2">
              <input
                formControlName="new_customer_address"
                [class]="inputClass"
                placeholder="Optional"
              />
            </app-field>
          </div>
        }

        @if (fixedOrigin(); as pickup) {
          <div class="flex flex-wrap items-center gap-2 rounded-control bg-cr-tint px-3 py-2 sm:col-span-2">
            <app-icon name="map-pin" [size]="16" class="text-cr-blue" />
            <span class="cr-meta">Origin</span>
            <strong class="text-sm">{{ pickup.place }}</strong>
            <span class="cr-num text-xs text-cr-ink-muted">{{ pickup.lat.toFixed(5) }}, {{ pickup.lng.toFixed(5) }}</span>
          </div>
        } @else {
          <app-location-field
            label="Origin"
            [required]="tripType() === 'normal'"
            [uppercase]="tripType() !== 'normal'"
            [value]="origin()"
            [error]="errorFor('origin')"
            placeholder="e.g. Pagadian"
            hint="Pin it on the map to record the coordinates."
            (changed)="origin.set($event)"
            (touched)="form.get('origin')?.markAsTouched()"
          />
        }

        @if (customerPricingMode() === 'location') {
          <div class="grid gap-3 sm:col-span-2 sm:grid-cols-2">
            @if (coveredCitiesOnly()) {
              <app-field label="Destination" required [error]="errorFor('destination')">
                <select aria-label="Destination" [class]="inputClass" [disabled]="saving()"
                  [value]="selectedRateDestination()?.id ?? ''" (change)="pickRateDestination($any($event.target).value)"
                  (blur)="form.controls.destination.markAsTouched()">
                  <option value="" disabled>Choose a covered city</option>
                  @for (route of routeDestinations(); track route.id) {
                    <option [value]="route.id">{{ route.label }}</option>
                  }
                </select>
              </app-field>
            } @else {
              <app-field label="Rate destination" required>
                <app-search-picker placeholder="Search covered destinations" resultsLabel="Covered destinations"
                  [items]="routeDestinations()" [selectedLabel]="selectedRateDestination()?.label ?? null"
                  [disabled]="saving()" (picked)="pickRateDestination($event)" />
              </app-field>
            }
            <app-field label="Truck for this rate" required [error]="errorFor('customer_rate_id')">
              <select formControlName="customer_rate_id" aria-label="Truck for this rate" [class]="inputClass">
                <option value="">{{ selectedRateDestination() ? 'Choose a truck' : 'Choose a destination first' }}</option>
                @for (option of selectedRateDestination()?.rates ?? []; track option.id) {
                  <option [value]="option.id">{{ option.label }}</option>
                }
              </select>
            </app-field>
            @if (selectedRateDestination(); as route) {
              @if (fixedOrigin(); as pickup) {
                <p class="cr-meta sm:col-span-2">{{ pickup.place }} → {{ route.label }} · {{ fmtKm(route.oneWayKm) }} one way</p>
              } @else if (route.origin) {
                <p class="cr-meta sm:col-span-2">Rate from {{ route.origin }} · {{ fmtKm(route.oneWayKm) }} one way</p>
              }
            }
          </div>
        }

        @if (!coveredCitiesOnly()) {
          <app-location-field
            label="Destination"
            [required]="tripType() === 'normal'"
            [uppercase]="tripType() !== 'normal'"
            [value]="destination()"
            [error]="errorFor('destination')"
            placeholder="e.g. Ozamis"
            [hint]="customerPricingMode() === 'location' ? 'Pin the delivery address if you have it.' : 'Pinning both ends fills in the distance.'"
            (changed)="destination.set($event)"
            (touched)="form.get('destination')?.markAsTouched()"
          />
        }

        <app-field label="Trip type" class="sm:col-span-2">
          <select formControlName="trip_type" [class]="inputClass">
            @for (type of tripTypes; track type) {
              <option [value]="type">{{ tripTypeLabels[type] }}</option>
            }
          </select>
        </app-field>

        @if (tripType() === 'special') {
          <app-field label="Warehouse name" class="sm:col-span-2"
            hint="Optional. Printed with the destination on the billing sheet.">
            <input formControlName="warehouse_name" maxlength="255" [class]="inputClass" class="uppercase" />
          </app-field>
        }

        @if (deliveryStoresEnabled()) {
        <section class="rounded-control border border-cr-line p-3 sm:col-span-2">
          <app-field
            label="Delivery stores (optional)"
            [hint]="editing()
              ? 'Add or reorder stops in delivery order. Saving delivery stores keeps the trip’s existing destination.'
              : 'The final stop fills in the destination using its address or store name.'"
          >
            <input
              #storeSearchInput
              type="search"
              role="combobox"
              autocomplete="off"
              aria-autocomplete="list"
              [attr.aria-expanded]="showStoreResults()"
              [attr.aria-controls]="showStoreResults() ? storeListId : null"
              [attr.aria-activedescendant]="showStoreResults() && activeStore() >= 0 ? storeListId + '-' + activeStore() : null"
              [class]="inputClass"
              placeholder="Search by store number or name"
              [value]="storeSearch()"
              [disabled]="storePickerDisabled()"
              (input)="storeSearch.set(storeSearchInput.value)"
              (keydown.arrowdown)="stepStore($event, 1)"
              (keydown.arrowup)="stepStore($event, -1)"
              (keydown.escape)="clearStoreSearch($event)"
              (keydown.enter)="selectMatchingStore($event)"
            />
          </app-field>

          @if (storeSearch().trim() && availableStores().length && stops().length < 50) {
            @if (matchingStores().length) {
              <ul #storeResults [id]="storeListId" role="listbox" aria-label="Matching delivery stores"
                class="mt-2 max-h-44 divide-y divide-cr-line overflow-y-auto rounded-control border border-cr-line">
                @for (store of matchingStores(); track store.id; let i = $index) {
                  <li role="presentation">
                    <button type="button" role="option" tabindex="-1" [id]="storeListId + '-' + i"
                      [attr.aria-selected]="activeStore() === i"
                      class="w-full px-3 py-2 text-left text-[13px] hover:bg-cr-tint aria-selected:bg-cr-tint aria-selected:text-cr-blue aria-selected:shadow-[inset_3px_0_var(--color-cr-blue)]"
                      [disabled]="saving()" (click)="addStop(store.id); storeSearchInput.focus()">
                      <span class="font-semibold">{{ storeLabel(store) }}</span>
                      @if (store.address && store.address !== storeLabel(store)) {
                        <span class="block text-xs text-cr-ink-muted">{{ store.address }}</span>
                      }
                    </button>
                  </li>
                }
              </ul>
            } @else {
              <p role="status" class="mt-2 text-[13px] text-cr-ink-muted">No matching delivery stores.</p>
            }
          } @else if (storePickerMessage(); as message) {
            <p role="status" class="mt-2 text-[13px] text-cr-ink-muted">{{ message }}</p>
          }

          @if (stops().length) {
            <ol cdkDropList [cdkDropListDisabled]="saving() || stops().length < 2"
              (cdkDropListDropped)="reorderStops($event.previousIndex, $event.currentIndex)"
              class="mt-3 divide-y divide-cr-line border-t border-cr-line">
              @for (stop of stops(); track stop; let index = $index; let last = $last) {
                <li cdkDrag cdkDragLockAxis="y" class="stop-row flex items-center gap-2 py-2 text-[13px]">
                  <span cdkDragHandle aria-hidden="true" title="Drag to reorder"
                    class="grid size-8 shrink-0 touch-none cursor-grab place-items-center rounded-control text-cr-ink-muted hover:bg-cr-tint hover:text-cr-blue active:cursor-grabbing"
                    [class.invisible]="saving() || stops().length < 2">
                    <svg width="16" height="20" viewBox="0 0 16 20" fill="currentColor">
                      <circle cx="5" cy="4" r="1.6"/><circle cx="11" cy="4" r="1.6"/>
                      <circle cx="5" cy="10" r="1.6"/><circle cx="11" cy="10" r="1.6"/>
                      <circle cx="5" cy="16" r="1.6"/><circle cx="11" cy="16" r="1.6"/>
                    </svg>
                  </span>
                  <div class="min-w-0 flex-1 break-words">
                    <div class="font-semibold">{{ index + 1 }}. {{ storeLabel(stop) }}</div>
                    @if (stop.address) {
                      <div class="text-cr-ink-muted">{{ stop.address }}</div>
                    }
                  </div>
                  <div class="flex flex-wrap gap-1">
                    <button type="button" [class]="stopActionClass" [disabled]="saving() || index === 0"
                      [attr.aria-label]="'Move ' + storeLabel(stop) + ' up'" (click)="moveStop(index, -1)">↑</button>
                    <button type="button" [class]="stopActionClass" [disabled]="saving() || last"
                      [attr.aria-label]="'Move ' + storeLabel(stop) + ' down'" (click)="moveStop(index, 1)">↓</button>
                    <button type="button" [class]="stopActionClass" [disabled]="saving()"
                      [attr.aria-label]="'Remove ' + storeLabel(stop)" (click)="removeStop(index)">Remove</button>
                  </div>
                </li>
              }
            </ol>
          }

          @if (editing() && (trip()?.trip_type ?? 'normal') === 'normal') {
            <div class="mt-3 flex flex-wrap items-center gap-3 text-[13px]">
              <button type="button" [class]="stopActionClass"
                [disabled]="saving() || !stopsChanged()" (click)="saveDeliveryStores()">
                Save delivery stores
              </button>
              @if (storeFeedback(); as feedback) {
                <span [class.text-cr-red]="!feedback.saved" [attr.role]="feedback.saved ? 'status' : 'alert'">{{ feedback.message }}</span>
              }
            </div>
          }
        </section>
        }

        <div class="sm:col-span-2">
          @let options = categoryOptions();
          <app-field label="Trip categories" [required]="requiresCargoCategory()"
            [error]="categorySubmitted() && requiresCargoCategory() && !hasCargoCategory() ? 'Select a trip category.' : null">
            <select #categoryPicker [class]="inputClass" [disabled]="saving() || !availableCategories().length"
              (change)="addTripCategory(categoryPicker.value); categoryPicker.value = ''">
              <option value="">{{ options === null ? 'Loading categories…' : 'Select a trip category' }}</option>
              @for (category of availableCategories(); track category) {
                <option [value]="category" [disabled]="category !== tripTypeLabels.stock_transfer && tripCategories().length >= cargoCategoryLimit">
                  {{ category }}
                </option>
              }
            </select>
          </app-field>

          @if (options === false) {
            <p class="mt-1 text-xs text-cr-red" role="alert">Could not load trip categories. Reopen the trip to retry.</p>
          } @else if (options && options.length === 0) {
            <p class="mt-1 text-xs text-cr-ink-muted">No active trip categories.</p>
          }
          @if (hasCargoCategory()) {
            <ul class="mt-2 flex flex-wrap gap-2" aria-label="Selected trip categories">
              @if (tripType() === 'stock_transfer') {
                <li class="rounded-full bg-cr-tint px-2.5 py-1 text-[13px]">{{ tripTypeLabels.stock_transfer }}</li>
              }
              @for (category of tripCategories(); track category) {
                <li class="inline-flex max-w-full items-center gap-1 rounded-full bg-cr-tint px-2.5 py-0.5 text-[13px]">
                  <span class="break-words">{{ category }}</span>
                  <button type="button" class="grid size-7 shrink-0 place-items-center rounded-full hover:bg-cr-surface"
                    [attr.aria-label]="'Remove category ' + category" [disabled]="saving()" (click)="removeTripCategory(category)">
                    <app-icon name="close" [size]="13" />
                  </button>
                </li>
              }
            </ul>
          }
        </div>

        <app-field label="Weight (kg)" required [error]="errorFor('weight_kg')">
          <input
            type="number"
            min="1"
            formControlName="weight_kg"
            [class]="inputClass + ' cr-num'"
            placeholder="e.g. 3200"
          />
        </app-field>

        <app-field label="Vehicle" required [hint]="vehiclePricingHint()" [error]="errorFor('vehicle_id')">
          <app-search-picker placeholder="Search by plate or model" resultsLabel="Matching vehicles"
            [items]="vehicleOptions()" [selectedLabel]="selectedVehicleLabel()" [active]="open()" [disabled]="saving()"
            (picked)="pickVehicle($event)" />
        </app-field>

        <app-field label="Current odometer (km, optional)" [error]="errorFor('pre_trip_odometer_km')"
          hint="Enter the truck’s total reading before this trip.">
          <input type="number" min="0" max="9999999" step="1" formControlName="pre_trip_odometer_km"
            [class]="inputClass + ' cr-num'" />
        </app-field>

        @if (canViewPricing() && (customerPricingMode() !== 'location' || chosenVehicle()?.chiller_profile)) {
          <app-field
            [label]="customerPricingMode() === 'zone' ? 'Truck class' : 'Truck class and rate card'"
            [hint]="tripType() === 'stock_transfer' ? 'Stock transfer pricing uses the truck size.' : 'Rates use the selected class, vehicle size, and trip distance.'"
          >
            <select formControlName="truck_category_id" aria-label="Class of truck" [class]="inputClass">
              <option value="">{{ vehicleClassName() ? 'Vehicle class · ' + vehicleClassName() : 'Use vehicle class' }}</option>
              @if (savedTruckClassOption(); as category) {
                <option [value]="category.id">{{ category.name }}</option>
              }
              @for (category of truckClasses(); track category.id) {
                <option [value]="category.id">{{ category.name }}</option>
              }
            </select>
            @if (sizeRateHint(); as message) {
              <p class="mt-1 text-[12px] text-cr-ink-muted" role="status">{{ message }}</p>
            }
            @if (truckClassLoadFailed()) {
              <p role="alert" class="mt-1 text-xs text-cr-red">Could not load truck classes. Reopen the trip to retry.</p>
            }
          </app-field>
        }

        @if (assignedDriver(); as assigned) {
          <app-field
            label="Driver"
            required
            [error]="errorFor('driver_id')"
            [hint]="
              swapping()
                ? 'For this trip only. ' + assigned.name + ' stays assigned to ' + vehicleLabel() + '.'
                : 'Assigned to ' + vehicleLabel() + '. Swapping changes this trip only.'
            "
          >
            @if (swapping()) {
              <div class="flex items-center gap-2">
                <app-search-picker class="min-w-0 flex-1" placeholder="Search by driver name" resultsLabel="Matching drivers"
                  [items]="driverOptions()" [selectedLabel]="selectedDriverLabel()" [active]="open()" [disabled]="saving()"
                  (picked)="form.controls.driver_id.markAsDirty(); form.controls.driver_id.setValue($event)" />
                <button
                  type="button"
                  class="h-10 flex-none rounded-control border border-cr-line px-3 text-[12px] font-semibold text-cr-blue transition-colors hover:bg-cr-tint"
                  (click)="keepAssigned()"
                >
                  Use {{ assigned.name }}
                </button>
              </div>
            } @else {
              <div
                class="flex h-10 items-center justify-between gap-2 rounded-control border border-cr-line bg-cr-tint px-3 text-[14px]"
              >
                <span class="truncate font-semibold">{{ assigned.name }}</span>
                <button
                  type="button"
                  class="flex-none text-[12px] font-semibold text-cr-blue hover:underline"
                  (click)="swapping.set(true)"
                >
                  Swap driver for this trip
                </button>
              </div>
            }
          </app-field>
        } @else {
          <app-field
            label="Driver"
            required
            [error]="errorFor('driver_id')"
            [hint]="vehicleId() ? 'This truck has no driver assigned, so name one here.' : ''"
          >
            <app-search-picker placeholder="Search by driver name" resultsLabel="Matching drivers"
              [items]="driverOptions()" [selectedLabel]="selectedDriverLabel()" [active]="open()" [disabled]="saving()"
              (picked)="form.controls.driver_id.markAsDirty(); form.controls.driver_id.setValue($event)" />
          </app-field>
        }

        <app-helper-picker
          hint="Optional — add as many as the load needs."
          [drivers]="helperChoices()"
          [driverId]="driverId()"
          [active]="open()"
          [disabled]="saving()"
          [(value)]="helpers"
        />

        <app-field label="Scheduled" required [error]="errorFor('scheduled_at')">
          <input type="datetime-local" formControlName="scheduled_at" [class]="inputClass" />
        </app-field>

        <app-field label="Status" [hint]="statusHint()">
          <select formControlName="status" [class]="inputClass">
            @for (s of statuses; track s) {
              <option [value]="s">{{ label(s) }}</option>
            }
          </select>
        </app-field>

        @if (enteringPast() && trip()?.status !== 'delivered') {
          <p class="rounded-control bg-cr-tint px-3 py-2 text-[12px] text-cr-ink-muted">
            For a past trip. Its invoice and income are dated the day it was delivered.
          </p>
          <app-field label="Delivered on" hint="Blank uses the scheduled time.">
            <input type="datetime-local" formControlName="delivered_at" [class]="inputClass" />
          </app-field>
          <app-field label="Received by">
            <input
              type="text"
              formControlName="receiver_name"
              [class.uppercase]="tripType() !== 'normal'"
              placeholder="Optional"
              [class]="inputClass"
            />
          </app-field>
        }
        <app-field label="Notes / remarks" class="sm:col-span-2" hint="These remarks appear on the customer’s billing sheet." [error]="errorFor('notes')">
          <textarea formControlName="notes" aria-label="Notes / remarks" rows="2" maxlength="2000"
            class="w-full resize-y rounded-control border border-cr-line px-3 py-2 text-sm focus:border-cr-blue"
            placeholder="e.g. Use the loading entrance on the north side"></textarea>
        </app-field>
        <div class="rounded-control border border-cr-line px-3 py-3 sm:col-span-2">
          <div class="flex flex-wrap items-center gap-2">
            <p class="text-[13px] font-semibold">Price</p>
            @if (manuallyPriced()) {
              <span
                class="inline-flex items-center rounded-full bg-cr-tint px-2 py-[3px] text-[10px] font-semibold tracking-[0.06em] text-cr-blue uppercase"
              >
                Custom price
              </span>
            }
          </div>

          @if (trip(); as t) {
            @if (t.price_cents !== null) {
              <p class="mt-2 text-[13px]">
                <span class="text-cr-ink-muted">Current price</span>
                <span class="cr-num ml-1 font-semibold">{{ t.customer_rate_id ? fmtPesos(t.price_cents, t.currency) : money(t.price_cents, t.currency) }}</span>
              </p>
            }
          }

          <div class="mt-3 grid gap-3" [class]="showCompanyZone() ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
            @if (customerRates()?.card; as card) {
              @if (bookingCards().length && tripType() !== 'stock_transfer') {
                <app-field label="CDI rate card">
                  <select #cardPicker aria-label="CDI rate card" [class]="inputClass" (change)="chooseBookingCard(cardPicker.value)">
                    <option value="" [selected]="!bookingCard()">Default CDI rates</option>
                    @for (named of bookingCards(); track named.id) {
                      <option [value]="named.id" [selected]="bookingCard()?.id === named.id">{{ named.name }}</option>
                    }
                  </select>
                </app-field>
              }
              @if (customerPricingMode() !== 'location' && (canPrice() || !manuallyPriced()) && (card.rates.length || savedCustomerRate())) {
                <app-field
                  [label]="customerPricingMode() === 'zone' ? 'Pricing zone' : 'Pricing rate'"
                  [hint]="customerPricingMode() === 'zone' ? (bookingCard() ? 'Choose a zone for this truck from the selected card.' : 'Use the trip distance or choose a zone for this truck.') : selectedCustomerRate()?.notes ?? undefined"
                  [error]="errorFor('customer_rate_id')"
                  [class]="editing() ? 'sm:col-span-3' : ''"
                >
                  <select formControlName="customer_rate_id" [attr.aria-label]="customerPricingMode() === 'zone' ? 'Pricing zone' : 'Pricing rate'" [class]="inputClass">
                    @if (bookingCard()) {
                      <option value="" disabled>Select a rate</option>
                    } @else if (editing() && !customerPricingOnly()) {
                      <option value="" disabled>Select a rate</option>
                      <option [value]="DEFAULT_RATE">Company Bands</option>
                    } @else {
                      <option value="">{{ customerPricingMode() === 'zone' ? 'Automatic from distance' : 'Automatic' }}</option>
                    }
                    @if (savedCustomerRate(); as saved) {
                      <option [value]="saved.id">{{ saved.label }} · {{ fmtPesos(saved.amount_cents, saved.currency) }} (booked rate)</option>
                    }
                    @for (rate of selectableCustomerRates(); track rate.id) {
                      @if (rate.id !== savedCustomerRate()?.id) {
                        <option [value]="rate.id">{{ rate.label }}{{ customerPricingMode() === 'zone' ? '' : ' · ' + fmtPesos(rate.amount_cents, card.currency) }}</option>
                      }
                    }
                    @if (customerPricingMode() === 'zone' && !selectableCustomerRates().length) {
                      @for (rate of card.rates; track rate.id) {
                        @if (rate.zoned) {
                          <option disabled>{{ rate.label }}</option>
                        }
                      }
                    }
                  </select>
                  @if (customerPricingMode() === 'zone' && !selectableCustomerRates().length) {
                    <p class="cr-meta mt-1" role="status">No zone covers this truck. {{ customerZoneClassHint() }} Choose a vehicle size covered by the listed rates.</p>
                  }
                </app-field>
              }
            }
            @if (showCompanyZone()) {
              <app-field label="Pricing zone" hint="Choose a zone directly or let the distance pick one.">
                <select formControlName="zone_id" aria-label="Pricing zone" [class]="inputClass">
                  <option value="">Automatic</option>
                  @if (savedZoneOption(); as zone) {
                    <option [value]="zone.id">{{ zone.name }}</option>
                  }
                  @for (zone of selectableZones(); track zone.id) {
                    <option [value]="zone.id">{{ zone.name }} · {{ zone.band }}</option>
                  }
                </select>
                @if (zoneLoadFailed()) {
                  <p class="mt-1 text-xs text-cr-red" role="alert">Could not load pricing zones.</p>
                }
              </app-field>
            }
            <app-field
              label="Kilometers (optional)"
              [error]="errorFor('km')"
              [hint]="
                deliveryStoresEnabled() && stops().length > 1
                  ? 'If entered, include the full route through all stops.'
                  : 'Leave blank when the distance is unknown.'
              "
            >
              <input
                type="number"
                min="0"
                step="0.001"
                formControlName="km"
                [class]="inputClass + ' cr-num'"
                placeholder="e.g. 200"
              />
            </app-field>
            @if (!customerPricingOnly() && (!customerHasNoRates() || canPrice())) {
              <app-field
                label="Price (₱)"
                [hint]="
                  !canPrice()
                    ? 'Only someone who manages Pricing can type a price.'
                    : customerHasNoRates()
                      ? 'Enter the price agreed with this customer.'
                    : customTyped()
                      ? 'Custom price. Clear it to use the automatic price.'
                      : 'Leave blank to use the automatic price.'
                "
                [error]="errorFor('custom_price')"
              >
                <input
                  type="text" moneyInput
                  min="0"
                  step="0.01"
                  formControlName="custom_price"
                  [class]="inputClass + ' cr-num'"
                  [placeholder]="pricePlaceholder()"
                />
              </app-field>
            }
          </div>

          @if (canViewPricing() && !customerHasNoRates() && !keepBookedCustomerPrice() && (!customerPricingOnly() || customerRates()?.card?.rates?.length)) {
            <div class="mt-2 flex flex-wrap items-center gap-2 text-[13px]" role="status" aria-label="Trip rate preview">
              @if (customerPricingOnly()) {
                @if (customerPricingMode() === 'location' && !selectedCustomerRate()) {
                  <span class="text-xs text-cr-ink-muted">Choose the destination and truck to see the trip price.</span>
                } @else if (currentPreview(); as quote) {
                  @if (quote.cents !== null && quote.customer_rate_id) {
                    <span class="cr-num font-semibold">{{ fmtPesos(quote.cents, quote.currency) }}</span>
                    <span class="text-xs text-cr-ink-muted">{{ quote.customer_rate_label }}</span>
                    @if (selectedCustomerRate()?.zoned && quote.km === 0) {
                      <span class="text-xs text-cr-ink-muted">Priced at the selected rate’s minimum distance.</span>
                    }
                    @if (quote.diesel.price_per_litre_cents; as dieselCents) {
                      <span class="text-xs text-cr-ink-muted">Diesel {{ fmtPesos(dieselCents, quote.currency) }}/L</span>
                    }
                    @if (quote.fuel_rule === 'route' && quote.card_cents !== null) {
                      <span class="text-xs text-cr-ink-muted">{{ fmtPesos(quote.card_cents, quote.currency) }} base + {{ fmtPesos(quote.fuel_surcharge_cents, quote.currency) }} fuel</span>
                    }
                  } @else {
                    <span class="text-xs text-cr-ink-muted">{{ quote.reason ?? 'No customer rate matches this trip.' }}</span>
                  }
                } @else {
                  <span class="text-xs text-cr-ink-muted">{{ previewFailed() ? 'Could not load the customer price.' : 'Calculating trip price…' }}</span>
                  @if (previewFailed()) {
                    <button type="button" class="font-semibold text-cr-blue hover:underline" (click)="reloadCustomerRates()">Retry</button>
                  }
                }
              } @else if (selectedCustomerRate(); as rate) {
                <span class="text-cr-ink-muted">Customer rate</span>
                @if (rate.zoned || rate.route_fuel) {
                  @if (currentPreview(); as quote) {
                    @if (quote.cents !== null) {
                      <span class="cr-num font-semibold" [class.line-through]="customTyped()">{{ fmtPesos(quote.cents, quote.currency) }}</span>
                      @if (quote.diesel.price_per_litre_cents; as dieselCents) {
                        <span class="text-xs text-cr-ink-muted">Diesel {{ fmtPesos(dieselCents, quote.currency) }}/L</span>
                      }
                    } @else {
                      <span class="text-xs text-cr-ink-muted">{{ quote.reason }}</span>
                    }
                  } @else {
                    <span class="text-xs text-cr-ink-muted">{{ previewFailed() ? 'Could not load the customer rate preview.' : 'Calculating customer rate…' }}</span>
                  }
                } @else {
                  <span class="cr-num font-semibold" [class.line-through]="customTyped()">{{ fmtPesos(rate.amount_cents, rate.currency) }}</span>
                }
                <span class="text-xs text-cr-ink-muted">{{ rate.label }}</span>
                @if (customTyped()) { <span class="text-xs text-cr-ink-muted">Custom price applies</span> }
              } @else if (needsCustomerRate()) {
                <span class="text-cr-ink-muted">{{ customerRates()?.card ? 'Select a customer rate to see the trip price.' : 'Waiting for the customer rate card.' }}</span>
              } @else {
                <span class="text-cr-ink-muted">
                  {{ tripType() === 'stock_transfer' ? 'Stock transfer rate' : (pricingClassName() ? pricingClassName() + ' rate' : 'Zone price') }}
                </span>
                @if (currentPreview(); as q) {
                  @if (q.cents !== null) {
                    <span class="cr-num font-semibold" [class.line-through]="customTyped()" [class.text-cr-ink-muted]="customTyped()">
                      {{ money(q.cents, q.currency) }}
                    </span>
                    <span class="text-[12px] text-cr-ink-muted">
                      @if (q.km > 0) { · {{ q.km }} km }
                      @if (q.zone) { · {{ q.zone.name }} }
                      @if (q.bracket) { · {{ q.bracket.label }} }
                      @if (q.volume) { · Scaled to {{ q.volume.cbm }} CBM }
                      @if (customTyped()) { · Custom price applies }
                    </span>
                  } @else {
                    <span class="text-[12px] text-cr-ink-muted">
                      {{ q.reason ?? 'No zone covers this distance yet.' }}
                    </span>
                  }
                } @else {
                  <span class="text-[12px] text-cr-ink-muted">
                    {{ previewFailed() ? 'Could not load the rate preview.' : 'Calculating rate…' }}
                  </span>
                }
              }
            </div>
          }

          @if (canViewPricing() && (selectableZones().length || additionalZoneId() || zoneLoadFailed())) {
            <fieldset class="mt-3 border-t border-cr-line pt-3" [disabled]="!hasNotes()">
              <app-field label="Additional zone (optional)" [hint]="hasNotes()
                ? 'Adds the zone rate, crew salaries and allowance. Clearing remarks removes the additional zone.'
                : 'Enter remarks above to add a second zone charge.'">
                <select formControlName="additional_zone_id" aria-label="Additional zone" [class]="inputClass">
                  <option value="">No additional charge</option>
                  @if (additionalZoneId() && !additionalZoneAvailable()) {
                    <option [value]="additionalZoneId()" disabled>Unavailable zone</option>
                  }
                  @for (zone of selectableZones(); track zone.id) {
                    <option [value]="zone.id" [disabled]="zone.id === excludedAdditionalZoneId()">{{ zone.name }} · {{ zone.band }}</option>
                  }
                </select>
              </app-field>
              @if (zoneLoadFailed() && !showCompanyZone()) {
                <p class="mt-2 text-xs text-cr-red" role="alert">Could not load pricing zones.</p>
              }
              @if (additionalZoneId()) {
                <div class="mt-2 text-sm" aria-live="polite">
                  @if (!additionalZoneAvailable() || additionalZoneId() === excludedAdditionalZoneId()) {
                    <p class="text-cr-red">Choose a different available zone.</p>
                  } @else if (additionalQuote(); as result) {
                    @if (result.cents === null) {
                      <p class="text-cr-red">No rate available for this zone and truck. Choose another zone or remove the charge.</p>
                    } @else if (basePrice() !== null) {
                      <div class="flex flex-wrap items-center justify-between gap-2 rounded-control bg-cr-tint p-3">
                        <span class="cr-num">{{ fmtPesos(basePrice()!, result.currency) }} + {{ fmtPesos(result.cents, result.currency) }}</span>
                        <strong class="cr-num">Trip total {{ fmtPesos(basePrice()! + result.cents, result.currency) }}</strong>
                      </div>
                    } @else {
                      <p>Additional charge {{ fmtPesos(result.cents, result.currency) }}. Set a base price to see the total.</p>
                    }
                  } @else {
                    <p>Calculating additional charge…</p>
                  }
                </div>
              }
            </fieldset>
          }

          @if (!editing() && !customTyped() && currentPreview()?.cents != null) {
            <div class="mt-2 space-y-1 text-xs text-cr-ink-muted">
              <p>{{ terms.pricing }}</p>
              <p>{{ terms.additionalCharges }}</p>
            </div>
          }

          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <app-field label="Allowance (₱)" [hint]="crewDefaults()?.allowance_cents != null ? rateCardHint + ' Paid from Cash on hand.' : 'Paid from Cash on hand.'">
              <input
                type="text" moneyInput
                min="0"
                step="0.01"
                formControlName="allowance"
                [class]="inputClass + ' cr-num'"
                [placeholder]="ratePlaceholder(crewDefaults()?.allowance_cents)"
              />
            </app-field>
            <app-field label="Toll (₱)" hint="Optional">
              <input
                type="text" moneyInput
                min="0"
                step="0.01"
                formControlName="toll"
                [class]="inputClass + ' cr-num'"
                placeholder="0.00"
              />
            </app-field>
          </div>
        </div>

        @if (open() && canManageTrips()) {
          <section class="rounded-control border border-cr-line p-3 sm:col-span-2" aria-label="Fuel projection">
            <h3 class="text-[13px] font-semibold">Fuel projection</h3>
            <div class="mt-2 grid gap-3 sm:grid-cols-2">
              <app-field label="Diesel price (₱/L)" [error]="errorFor('fuel_price')">
                <input type="text" moneyInput min="0.01" max="1000" step="0.01" formControlName="fuel_price"
                  [class]="inputClass + ' cr-num'" placeholder="e.g. 89" />
              </app-field>
              <app-field label="Expected fuel economy (km/L)" [error]="errorFor('fuel_efficiency')">
                <input type="number" min="0.1" max="100" step="0.01" formControlName="fuel_efficiency"
                  [class]="inputClass + ' cr-num'" placeholder="e.g. 4" />
              </app-field>
            </div>
            @if (fuelPreview(); as fuel) {
              <p class="mt-2 flex flex-wrap gap-x-3 text-[13px]" aria-live="polite">
                <span>{{ fmtKm(fuel.distance) }} at {{ fuel.efficiency }} km/L</span>
                <strong class="cr-num">{{ fmtLitres(fuel.litres) }}</strong>
                @if (fuel.cost !== null) { <strong class="cr-num">{{ fmtPesos(fuel.cost) }}</strong> }
              </p>
            } @else {
              <p class="mt-2 text-[12px] text-cr-ink-muted">Enter planned kilometers and fuel economy to preview the fuel needed.</p>
            }
          </section>
          <app-trip-analyzer class="block sm:col-span-2" [draft]="analysisDraft()"
            [validInputs]="form.controls.pre_trip_odometer_km.valid && form.controls.fuel_price.valid && form.controls.fuel_efficiency.valid"
            (useFuelInputs)="useSuggestedFuel($event)" />
        }

        <div class="rounded-control border border-cr-line px-3 py-3 sm:col-span-2">
          <p class="text-[13px] font-semibold">Crew salaries</p>
          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <app-field label="Driver salary (₱)" [hint]="driverSalaryHint()" [error]="errorFor('driver_salary')">
              <input type="text" moneyInput min="0" max="1000000" step="0.01" formControlName="driver_salary"
                [class]="inputClass + ' cr-num'" [readOnly]="saving()" [placeholder]="ratePlaceholder(crewDefaults()?.driver_salary_cents)" />
            </app-field>
            <app-field label="Total helper salary (₱)" [hint]="helperSalaryHint()" [error]="errorFor('helper_salary')">
              <input type="text" moneyInput min="0" max="1000000" step="0.01" formControlName="helper_salary"
                [class]="inputClass + ' cr-num'" [readOnly]="saving()" [placeholder]="ratePlaceholder(crewDefaults()?.helper_salary_cents)" />
            </app-field>
          </div>
          @if (trip()?.status === 'delivered' && canManageTrips()) {
            <div class="mt-3 flex flex-wrap items-center gap-3">
              <button type="button" class="rounded-control border border-cr-line px-3 py-2 text-[13px] font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50"
                [disabled]="saving() || (!form.controls.driver_salary.dirty && !form.controls.helper_salary.dirty)"
                (click)="saveCrewSalaries()">Save crew salaries</button>
              <p class="text-[12px] text-cr-ink-muted">Applies to the crew already assigned to this trip.</p>
            </div>
            @if (salaryFeedback(); as feedback) {
              <p class="mt-2 text-[12px]" [class.text-cr-success]="feedback.saved" [class.text-cr-red]="!feedback.saved"
                [attr.role]="feedback.saved ? 'status' : 'alert'">{{ feedback.message }}</p>
            }
          }
        </div>

        @if (showsPayment()) {
          <div class="rounded-control border border-cr-line px-3 py-3 sm:col-span-2">
            <div class="flex flex-wrap items-center gap-2">
              <p class="text-[13px] font-semibold">Invoice</p>
              @if (trip()?.invoice; as inv) {
                <span class="text-[12px] text-cr-ink-muted">
                  {{ inv.number }} · {{ label(inv.status) }} · paid
                  <span class="cr-num">{{ money(inv.paid_cents, inv.currency) }}</span>
                  of <span class="cr-num">{{ money(inv.due_cents, inv.currency) }}</span>
                </span>
                <a
                  class="ml-auto text-[12px] font-semibold text-cr-blue hover:underline"
                  href=""
                  (click)="$event.preventDefault(); openInvoice(inv.id)"
                  >Open invoice</a
                >
              }
            </div>

            @if (trip()?.invoice?.balance_cents === 0) {
              <p class="mt-2 text-[12px] text-cr-ink-muted">Paid in full.</p>
            } @else if (canBill()) {
              <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <app-field
                  [label]="trip()?.invoice ? 'Record a payment' : 'Payment'"
                  [hint]="
                    trip()?.invoice
                      ? 'Leave as is to keep the balance open.'
                      : 'An invoice is raised either way. Mark it paid if the customer already settled.'
                  "
                >
                  <select formControlName="payment_status" [class]="inputClass">
                    <option value="unpaid">{{ trip()?.invoice ? 'No payment now' : 'Unpaid' }}</option>
                    <option value="paid">{{ trip()?.invoice ? 'Pay the balance' : 'Paid in full' }}</option>
                    <option value="partial">Part paid</option>
                  </select>
                </app-field>

                @if (paymentStatus() === 'partial') {
                  <app-field label="Amount paid (₱)" required [error]="errorFor('paid_amount')">
                    <input
                      type="text" moneyInput
                      min="0.01"
                      step="0.01"
                      formControlName="paid_amount"
                      [class]="inputClass + ' cr-num'"
                    />
                  </app-field>
                }

                @if (paymentStatus() !== 'unpaid') {
                  <app-field label="Date paid" hint="Blank uses the delivery date.">
                    <input type="date" formControlName="paid_on" [max]="today" [class]="inputClass" />
                  </app-field>
                  <app-field label="How">
                    <select formControlName="payment_method" [class]="inputClass">
                      <option value="bank_transfer">Bank transfer</option>
                      <option value="cash">Cash</option>
                      <option value="cheque">Cheque</option>
                      <option value="gcash">GCash</option>
                      <option value="other">Other</option>
                    </select>
                  </app-field>
                  <app-field label="Reference">
                    <input
                      formControlName="payment_reference"
                      [class]="inputClass"
                      placeholder="OR number, transfer ref…"
                    />
                  </app-field>
                }
              </div>
            } @else {
              <p class="mt-2 text-[12px] text-cr-ink-muted">
                Only someone who manages Billing can record a payment.
              </p>
            }
          </div>
        }

        @if (trip(); as t) {
          @if (canSeeCosts()) {
            <app-trip-costs class="sm:col-span-2" [tripId]="t.id" />
          }
          <app-trip-history class="sm:col-span-2" [tripId]="t.id" />
        }

        @if (failure(); as message) {
          <p class="text-[13px] font-medium text-cr-red sm:col-span-2" role="alert">
            {{ message }}
          </p>
        }
      </form>

      <ng-container modal-footer>
        @if (editing()) {
          <button
            type="button"
            class="mr-auto inline-flex h-10 items-center gap-1.5 rounded-control border border-cr-line px-4 text-[14px] font-semibold text-cr-blue transition-colors hover:bg-cr-tint disabled:opacity-50"
            [disabled]="saving()"
            (click)="printTicket()"
          >
            <app-icon name="clipboard" [size]="16" />
            Print trip ticket
          </button>
        }
        <button
          type="button"
          class="h-10 rounded-control px-4 text-[14px] font-semibold text-cr-ink transition-colors hover:bg-cr-tint disabled:opacity-50"
          [disabled]="saving()"
          (click)="open.set(false)"
        >
          Cancel
        </button>
        <button
          type="button"
          class="h-10 rounded-control bg-cr-blue px-4 text-[14px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover disabled:opacity-60"
          [disabled]="saving() || needsCustomerRate() || additionalZoneBlocked()"
          (click)="submit()"
        >
          {{ saving() ? 'Saving…' : editing() ? 'Save changes' : 'Create trip' }}
        </button>
      </ng-container>
    </app-modal>
  `,
})
export class TripForm {
  private readonly tripApi = inject(TripService);
  private readonly router = inject(Router);
  private readonly vehiclesApi = inject(VehicleService);
  private readonly driversApi = inject(DriverService);
  private readonly fb = inject(FormBuilder);
  private readonly identity = inject(IdentityService);
  private readonly pricingApi = inject(PricingService);
  private readonly rateCardApi = inject(RateCardService);
  private readonly customersApi = inject(CustomerService);
  private readonly storesApi = inject(DeliveryStoreService);

  private readonly dialog = inject(TripDialog);
  private readonly costsPanel = viewChild(TripCostsPanel);
  private readonly historyPanel = viewChild(TripHistory);

  protected readonly open = this.dialog.open;
  protected readonly trip = this.dialog.trip;

  protected readonly saving = signal(false);
  protected readonly editing = computed(() => this.trip() !== null);

  protected printTicket(): void {
    const trip = this.trip();

    if (trip === null) return;

    this.open.set(false);
    void this.router.navigate(['/trips', trip.id, 'ticket']);
  }
  protected readonly billed = computed(() => !!this.trip()?.billed_at);
  protected readonly failure = signal<string | null>(null);
  protected readonly statuses = STATUSES;
  protected readonly tripTypeLabels = TRIP_TYPE_LABELS;
  protected readonly tripTypes = Object.keys(TRIP_TYPE_LABELS) as TripType[];
  protected readonly stopActionClass =
    'rounded-control border border-cr-line px-2 py-1 font-semibold hover:bg-cr-tint disabled:opacity-40';

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';
  protected readonly fmtKm = fmt.km;
  protected readonly fmtLitres = fmt.litres;
  protected readonly fmtPesos = fmt.pesos;
  protected readonly terms = estimateTerms;

  protected readonly vehicles = signal<Vehicle[]>([]);
  private readonly crew = signal<CrewOption[]>([]);
  protected readonly zones = signal<PricingZone[]>([]);
  protected readonly zoneLoadFailed = signal(false);
  private readonly truckCategoryDirectory = signal<TruckCategory[]>([]);
  protected readonly truckClassLoadFailed = signal(false);
  protected readonly truckClasses = computed(() => this.truckCategoryDirectory().filter((category) => category.status === 'active'));
  protected readonly savedZoneOption = computed(() => {
    const trip = this.trip();
    const id = trip?.zone_pinned ? trip.pricing_zone_id : null;

    const zone = this.zones().find((option) => option.id === id);
    const compatible = !zone || canPinPricingZone(zone, this.truckClass().category);

    return id && compatible && !this.selectableZones().some((option) => option.id === id)
      ? { id, name: trip?.pricing_zone ?? 'Saved pricing zone' }
      : null;
  });

  protected readonly drivers = computed(() => this.crew().filter((d) => d.role === 'driver'));
  protected readonly driverOptions = computed(() => this.drivers().map(({ id, name }) => ({ id, label: name })));
  protected readonly vehicleOptions = computed(() => this.vehicles().map(({ id, plate, model }) => ({ id, label: [plate, model].filter(Boolean).join(' — ') })));
  protected readonly selectedVehicleLabel = computed(() => this.vehicleOptions().find(({ id }) => id === this.vehicleId())?.label
    ?? (this.vehicleId() === this.trip()?.vehicle_id ? this.trip()?.vehicle_plate ?? null : null));
  protected readonly selectedDriverLabel = computed(() => this.driverOptions().find(({ id }) => id === this.driverId())?.label
    ?? (this.driverId() === this.trip()?.driver_id ? this.trip()?.driver_name ?? null : null));
  protected readonly helperChoices = computed(() => {
    const chosen = new Set(this.helpers());

    return this.crew().filter((d) => d.role === 'helper' || chosen.has(d.id));
  });

  protected readonly origin = signal<TripLocation>(BLANK_LOCATION);
  protected readonly destination = signal<TripLocation>(BLANK_LOCATION);
  protected readonly stops = signal<DeliveryStop[]>([]);
  protected readonly tripCategories = signal<string[]>([]);
  protected readonly categorySubmitted = signal(false);
  protected readonly cargoCategoryLimit = CARGO_CATEGORY_LIMIT;
  protected readonly categoryOptions = toSignal(
    toObservable(this.open).pipe(switchMap((open) => open
      ? this.tripApi.categories().pipe(startWith(null), catchError(() => of(false as const)))
      : of(null))),
    { initialValue: null },
  );
  protected readonly availableCategories = computed(() => (this.categoryOptions() || []).filter(
    (name) => name === TRIP_TYPE_LABELS.stock_transfer ? this.tripType() !== 'stock_transfer' : !this.hasTripCategory(name),
  ));
  private readonly savedStoreIds = signal<string[]>([]);
  protected readonly storeFeedback = signal<{ saved: boolean; message: string } | null>(null);
  protected readonly salaryFeedback = signal<{ saved: boolean; message: string } | null>(null);
  protected readonly stopsChanged = computed(() => {
    const saved = this.savedStoreIds();
    const stops = this.stops();
    return stops.length !== saved.length || stops.some((stop, index) => stop.store_id !== saved[index]);
  });
  private readonly storeDirectory = toSignal(
    toObservable(this.open).pipe(
      switchMap((open) => open
        ? allPages((query) => this.storesApi.list({ ...query, status: 'active' })).pipe(
            startWith(null),
            catchError(() => of('unavailable' as const)),
          )
        : of(null)),
    ),
    { initialValue: null },
  );
  protected readonly storeSearch = signal('');
  private static nextStoreList = 0;
  protected readonly storeListId = 'delivery-stores-' + TripForm.nextStoreList++;
  private readonly storeResults = viewChild<ElementRef<HTMLUListElement>>('storeResults');
  protected readonly availableStores = computed(() => {
    const stores = this.storeDirectory();
    return Array.isArray(stores) ? stores : [];
  });
  protected readonly matchingStores = computed(() => {
    const terms = this.storeSearch().trim().toLowerCase().split(/\s+/);

    return this.availableStores().filter((store) => {
      const text = [store.store_number, store.name, store.address].join(' ').toLowerCase();
      return terms.every((term) => text.includes(term));
    });
  });
  protected readonly storePickerDisabled = computed(() =>
    !this.deliveryStoresEnabled() || this.saving() || !this.availableStores().length || this.stops().length >= 50,
  );
  protected readonly showStoreResults = computed(() =>
    !!this.storeSearch().trim() && !this.storePickerDisabled() && this.matchingStores().length > 0,
  );
  protected readonly activeStore = linkedSignal({ source: this.matchingStores, computation: () => -1 });
  protected readonly storePickerMessage = computed(() => {
    const directory = this.storeDirectory();
    if (directory === null) return 'Loading stores…';
    if (directory === 'unavailable') return 'Could not load stores. Reopen the trip to retry.';
    if (this.stops().length >= 50) return '50 stops added';
    return directory.length ? null : 'No active stores in Store Management yet';
  });

  protected readonly form = this.fb.nonNullable.group({
    origin: ['', Validators.required],
    destination: ['', Validators.required],
    weight_kg: [0, [Validators.required, Validators.min(1)]],
    vehicle_id: ['', Validators.required],
    truck_category_id: [''],
    driver_id: ['', Validators.required],
    scheduled_at: ['', Validators.required],
    status: ['scheduled' as StatusValue],
    trip_type: ['normal' as TripType],
    warehouse_name: [''],
    notes: ['', Validators.maxLength(2000)],
    additional_zone_id: [''],
    delivered_at: [''],
    receiver_name: [''],
    km: ['', Validators.min(0)],
    pre_trip_odometer_km: this.fb.control<number | null>(null, [
      Validators.min(0), Validators.max(9_999_999), Validators.pattern(/^\d+$/),
    ]),
    fuel_price: this.fb.control<number | null>(null, [
      Validators.min(0.01), Validators.max(1000), Validators.pattern(/^\d+(\.\d{1,2})?$/),
    ]),
    fuel_efficiency: this.fb.control<number | null>(null, [
      Validators.min(0.1), Validators.max(100), Validators.pattern(/^\d+(\.\d{1,2})?$/),
    ]),
    custom_price: ['', Validators.min(0)],
    zone_id: [''],
    driver_salary: ['', [Validators.min(0), Validators.max(1_000_000)]],
    helper_salary: ['', [Validators.min(0), Validators.max(1_000_000)]],
    allowance: ['', Validators.min(0)],
    toll: ['', Validators.min(0)],
    customer_id: [''],
    customer_rate_id: [''],
    new_customer_name: [''],
    new_customer_contact: [''],
    new_customer_address: [''],
    payment_status: ['unpaid' as TripPaymentStatus],
    paid_amount: [''],
    paid_on: [''],
    payment_method: ['bank_transfer'],
    payment_reference: [''],
  });

  protected readonly today = new Date().toISOString().slice(0, 10);

  protected readonly canBill = computed(() => this.identity.can('billing.manage'));
  protected readonly canManageTrips = computed(() => this.identity.can('trips.manage'));
  protected readonly canSeeCosts = computed(
    () => this.identity.can('finance.view') || this.identity.can('expenses.view'),
  );

  protected readonly paymentStatus = toSignal(this.form.controls.payment_status.valueChanges, {
    initialValue: this.form.controls.payment_status.value,
  });
  protected readonly tripType = toSignal(this.form.controls.trip_type.valueChanges, {
    initialValue: this.form.controls.trip_type.value,
  });
  protected readonly hasCargoCategory = computed(() => this.tripCategories().length > 0 || this.tripType() === 'stock_transfer');
  protected readonly requiresCargoCategory = computed(() => {
    const trip = this.trip();
    return !trip?.cargo?.trim() || !!trip.trip_categories?.length || trip.trip_type === 'stock_transfer';
  });

  protected readonly NEW_CUSTOMER = NEW_CUSTOMER;
  protected readonly DEFAULT_RATE = DEFAULT_RATE;
  protected readonly customers = signal<Customer[]>([]);

  protected readonly addingCustomer = toSignal(
    this.form.controls.customer_id.valueChanges.pipe(map((id) => id === NEW_CUSTOMER)),
    { initialValue: false },
  );

  private readonly zoneId = toSignal(this.form.controls.zone_id.valueChanges, {
    initialValue: this.form.controls.zone_id.value,
  });
  protected readonly hasNotes = toSignal(this.form.controls.notes.valueChanges.pipe(
    map((value) => value.trim().length > 0),
  ), { initialValue: false });
  protected readonly additionalZoneId = toSignal(this.form.controls.additional_zone_id.valueChanges, { initialValue: '' });

  protected readonly canPrice = computed(() => this.identity.can('pricing.manage'));
  protected readonly canViewPricing = computed(() => this.identity.can('pricing.view') || this.canManageTrips());
  private readonly selectedCustomerId = toSignal(this.form.controls.customer_id.valueChanges, { initialValue: '' });
  private readonly chosenCustomerRateId = toSignal(this.form.controls.customer_rate_id.valueChanges, { initialValue: '' });
  private readonly customerPricingEnabled = computed(() => this.identity.customerPricingEnabled?.() === true);
  protected readonly ratesCustomerId = computed(() => {
    const id = this.selectedCustomerId();
    return this.customerPricingEnabled() && this.open() && this.canViewPricing() && this.tripType() !== 'stock_transfer' && id !== NEW_CUSTOMER ? id : '';
  });
  private readonly customerRatesVersion = signal(0);
  private readonly customerRatesQuery = computed(() => ({ id: this.ratesCustomerId(), version: this.customerRatesVersion() }));
  private readonly customerRateResult = toSignal(toObservable(this.customerRatesQuery).pipe(
    switchMap(({ id }) => id ? this.pricingApi.customerRates(id).pipe(
      map((card) => ({ id, card, failed: false })),
      startWith({ id, card: null, failed: false }),
      catchError(() => of({ id, card: null, failed: true })),
    ) : of(null)),
  ), { initialValue: null });
  private readonly chosenCardId = signal<string | null>(null);
  private readonly baseCustomerRates = computed(() => {
    const result = this.customerRateResult();
    return result?.id === this.ratesCustomerId() ? result : null;
  });
  protected readonly bookingCards = computed(() => this.baseCustomerRates()?.card?.named_cards?.filter(card => card.rates.length) ?? []);
  protected readonly bookingCard = computed(() => {
    const id = this.chosenCardId();
    return id === null ? this.bookingCards().find(card => card.rates.some(rate => rate.id === this.trip()?.customer_rate_id))
      : this.bookingCards().find(card => card.id === id);
  });
  protected readonly customerRates = computed(() => {
    const result = this.baseCustomerRates();
    const named = this.bookingCard();
    return named && result?.card ? { ...result, card: { ...result.card, rates: named.rates, uses_company_zones: false } } : result;
  });
  protected chooseBookingCard(id: string): void {
    this.chosenCardId.set(id);
    const rates = this.bookingCard()?.rates;
    const field = this.form.controls.customer_rate_id;
    field.markAsDirty();
    field.setValue(rates?.length === 1 ? rates[0].id : '');
  }

  protected readonly fixedOrigin = computed(() => this.editing() ? null : this.customerRates()?.card?.trip_origin);
  protected readonly deliveryStoresEnabled = computed(() => {
    if (this.tripType() !== 'normal') return false;
    const id = this.selectedCustomerId();
    if (!id || id === NEW_CUSTOMER) return true;
    const card = this.customerRates()?.card;
    if (card) return !card.trip_origin;

    // The customer can be selected before its rate card loads or without pricing access.
    const name = this.customers().find((customer) => customer.id === id)?.name
      ?? (this.trip()?.customer_id === id ? this.trip()?.customer : '');
    return !/^safee?xpress$/i.test((name ?? '').replace(/[ -]/g, ''));
  });
  private readonly tripOrigin = computed(() => this.fixedOrigin() ?? this.origin());
  protected readonly customerPricingOnly = computed(() => {
    const customerId = this.ratesCustomerId();
    return !!customerId && customerId !== this.trip()?.customer_id && this.customerRates()?.card?.rates.length !== 0;
  });
  protected readonly customerHasNoRates = computed(() => {
    const card = this.customerRates()?.card;
    return !this.editing() && card?.rates.length === 0 && !card.uses_company_zones;
  });
  protected readonly customerPricingMode = computed(() => {
    const rates = this.customerRates()?.card?.rates ?? [];
    const originalRates = rates.filter((rate) => !rate.copied_band);
    const card = originalRates.length ? originalRates : rates;
    if (!this.editing() && card.length && card.every((rate) => rate.route_fuel)) return 'location';
    if (card.length && card.every((rate) => rate.zoned)) return 'zone';
    return 'standard';
  });

  protected readonly selectableCustomerRates = computed(() => {
    const rates = this.customerRates()?.card?.rates ?? [];
    if (this.customerPricingMode() !== 'zone') return rates;

    const { category, size } = this.truckClass();
    return rates.filter((rate) => rate.zoned
      && (!category || !rate.zone?.truck_category_id || rate.zone.truck_category_id === category)
      && (!size || !rate.zone?.truck_size_id || rate.zone.truck_size_id === size))
      .sort((a, b) => (a.zone?.min_km ?? 0) - (b.zone?.min_km ?? 0) || a.label.localeCompare(b.label));
  });

  protected readonly customerZoneClassHint = computed(() => {
    const categories = new Set((this.customerRates()?.card?.rates ?? [])
      .filter((rate) => rate.zoned).map((rate) => rate.zone?.truck_category_id));
    const [id] = categories;
    const name = categories.size === 1 && id ? this.categoryName(id) : null;
    return name ? `This card uses the ${name} truck class.` : 'Check the selected truck class.';
  });

  private readonly rateDestinationId = signal('');
  private importedRouteLocations: { origin?: TripLocation; destination?: TripLocation } = {};
  protected readonly routeDestinations = computed(() => {
    const destinations = new Map<string, RateDestination>();
    for (const rate of this.customerRates()?.card?.rates ?? []) {
      if (!rate.route_fuel) continue;

      // Imported route rate labels use "destination · truck".
      const separator = rate.label.lastIndexOf(' · ');
      const label = separator === -1 ? rate.label : rate.label.slice(0, separator).trim();
      const id = label.toLowerCase();
      const destination = destinations.get(id) ?? {
        id, label, origin: rate.route_fuel.origin, oneWayKm: rate.route_fuel.round_trip_m / 2000, rates: [],
      };
      destination.rates.push({
        id: rate.id,
        label: separator === -1 ? 'Standard rate' : rate.label.slice(separator + 3).trim(),
      });
      destinations.set(id, destination);
    }
    return [...destinations.values()].sort((a, b) => a.label.localeCompare(b.label));
  });
  protected readonly selectedRateDestination = computed(() =>
    this.routeDestinations().find((option) => option.id === this.rateDestinationId()),
  );
  protected readonly coveredCitiesOnly = computed(() => !!this.fixedOrigin() && this.customerPricingMode() === 'location');
  private readonly tripDestination = computed(() => this.coveredCitiesOnly()
    ? { ...BLANK_LOCATION, place: this.selectedRateDestination()?.label ?? '' }
    : this.destination());


  protected pickRateDestination(id: string): void {
    const option = this.routeDestinations().find((destination) => destination.id === id);
    if (!option || id === this.rateDestinationId()) return;

    if (!this.coveredCitiesOnly()) {
      const destination = { ...BLANK_LOCATION, place: option.label };
      this.destination.set(destination);
      if (option.origin) {
        let origin = this.importedRouteLocations.origin;
        if (!this.origin().place.trim()) {
          origin = { ...BLANK_LOCATION, place: option.origin };
          this.origin.set(origin);
        }
        this.importedRouteLocations = { origin, destination };
      }
    }
    this.rateDestinationId.set(id);
    const rate = this.form.controls.customer_rate_id;
    rate.markAsDirty();
    rate.setValue(option.rates.length === 1 ? option.rates[0].id : '');
  }

  protected readonly savedCustomerRate = computed(() => {
    const trip = this.trip();
    if (!trip?.customer_rate_id || trip.price_cents === null || trip.customer_id !== this.ratesCustomerId()) return null;

    const bookedCard = this.bookingCards().find(card => card.rates.some(rate => rate.id === trip.customer_rate_id));
    if (bookedCard?.id !== this.bookingCard()?.id) return null;
    return {
      id: trip.customer_rate_id,
      label: trip.customer_rate_label ?? 'Booked customer rate',
      amount_cents: trip.price_cents - (trip.additional_zone_cents ?? 0),
      currency: trip.currency,
      notes: null,
      zoned: false,
      route_fuel: undefined,
    };
  });

  protected readonly selectedCustomerRate = computed(() => {
    const id = this.chosenCustomerRateId();
    if (!id || id === DEFAULT_RATE) return null;

    const saved = this.savedCustomerRate();
    if (saved?.id === id) return saved;

    const card = this.customerRates()?.card;
    const rate = this.selectableCustomerRates().find((entry) => entry.id === id);
    return card && rate ? { ...rate, currency: card.currency } : null;
  });

  protected readonly needsCustomerRate = computed(() => {
    if (this.bookingCard() && !this.selectedCustomerRate()) return true;
    if (this.customerHasNoRates()) return !this.canPrice() || !this.customTyped();
    if (!this.customerPricingOnly()) return false;
    const quote = this.currentPreview();
    return !quote?.customer_rate_id || quote.cents === null;
  });
  protected readonly showCompanyZone = computed(() =>
    this.canViewPricing() && this.tripType() !== 'stock_transfer' && !this.customerHasNoRates()
    && !this.customerPricingOnly() && !this.selectedCustomerRate(),
  );

  protected reloadCustomerRates(): void {
    this.customerRatesVersion.update((version) => version + 1);
  }

  protected readonly manuallyPriced = computed(() => !!this.trip()?.manually_priced);

  private readonly typedPrice = toSignal(this.form.controls.custom_price.valueChanges, {
    initialValue: this.form.controls.custom_price.value,
  });

  protected readonly customTyped = computed(() => !this.customerPricingOnly() && String(this.typedPrice() ?? '').trim() !== '');
  protected readonly keepBookedCustomerPrice = computed(() => {
    const trip = this.trip();
    return !this.customerPricingEnabled() && !!trip?.customer_rate_id
      && (trip.customer_id ?? '') === this.selectedCustomerId()
      && this.tripType() !== 'stock_transfer' && !this.zoneId() && !this.customTyped();
  });

  protected readonly currentPreview = computed(() => {
    const quote = this.preview();
    return quote && quote.request === this.quoteRequest() ? quote.breakdown : null;
  });
  protected readonly previewFailed = computed(() => {
    const result = this.preview();
    return result !== null && result.request === this.quoteRequest() && result.breakdown === null;
  });

  private readonly crewRates = computed(() => {
    if (this.editing()) return null;
    const base = this.currentPreview()?.crew_defaults;
    const extra = this.additionalQuote()?.crew;
    if (!extra) return base;
    const sum = (a?: number | null, b?: number | null) => a == null && b == null ? null : (a ?? 0) + (b ?? 0);
    return {
      driver_salary_cents: sum(base?.driver_salary_cents, extra.driver_salary_cents),
      helper_salary_cents: sum(base?.helper_salary_cents, extra.helper_salary_cents),
      allowance_cents: sum(base?.allowance_cents, extra.allowance_cents),
    };
  });

  protected readonly crewDefaults = computed(() => {
    const defaults = this.crewRates();
    if (!defaults) return null;

    const helperCount = this.helpers().filter((id) => id !== this.driverId()).length;

    return {
      ...defaults,
      driver_salary_cents: this.driverId() && !this.usingDesignatedDriver() ? defaults.driver_salary_cents : null,
      helper_salary_cents: helperCount > 0 && defaults.helper_salary_cents != null
        ? defaults.helper_salary_cents * helperCount
        : null,
    };
  });

  protected readonly rateCardHint = 'Leave blank to use the rate card.';

  protected readonly driverSalaryHint = computed(() => {
    if (!this.editing() && this.usingDesignatedDriver()) return 'Rate card skipped for the designated driver.';

    const quote = this.editing() ? null : this.currentPreview();
    const amount = this.crewRates()?.driver_salary_cents;
    return amount == null
      ? 'Leave blank to use the per-trip contract rate.'
      : `${this.fmtPesos(amount, quote?.currency)} driver rate from the card. ${this.rateCardHint}`;
  });

  protected readonly helperSalaryHint = computed(() => {
    const quote = this.editing() ? null : this.currentPreview();
    const amount = this.crewRates()?.helper_salary_cents;
    return amount == null
      ? 'Split among assigned helpers. Leave blank to use their per-trip contract rates.'
      : `${this.fmtPesos(amount, quote?.currency)} per helper from the card. ${this.rateCardHint}`;
  });

  protected ratePlaceholder(cents: number | null | undefined): string {
    return ((cents ?? 0) / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  protected readonly pricePlaceholder = computed(() => {
    const rate = this.selectedCustomerRate();
    return this.ratePlaceholder(rate && !rate.zoned && !rate.route_fuel ? rate.amount_cents : this.currentPreview()?.cents);
  });

  private readonly preview = signal<{ request: QuoteRequest; breakdown: QuoteBreakdown | null } | null>(null);

  private readonly weight = toSignal(this.form.controls.weight_kg.valueChanges, {
    initialValue: this.form.controls.weight_kg.value,
  });

  protected readonly vehicleId = toSignal(this.form.controls.vehicle_id.valueChanges, {
    initialValue: this.form.controls.vehicle_id.value,
  });
  private readonly truckCategoryId = toSignal(this.form.controls.truck_category_id.valueChanges, {
    initialValue: this.form.controls.truck_category_id.value,
  });
  protected readonly savedTruckClassOption = computed(() => {
    const id = this.truckCategoryId();
    return id && !this.truckClasses().some((category) => category.id === id)
      ? { id, name: this.categoryName(id) ?? 'Saved truck class' }
      : null;
  });

  protected readonly swapping = signal(false);

  protected readonly chosenVehicle = computed(() => {
    const id = this.vehicleId();

    return id ? (this.vehicles().find((v) => v.id === id) ?? null) : null;
  });

  private readonly chillerProfile = computed(() => {
    const vehicle = this.chosenVehicle();
    const category = this.truckCategoryId() || vehicle?.truck_category_id;
    return category && category === vehicle?.chiller_profile?.truck_category_id ? vehicle.chiller_profile : null;
  });

  protected readonly vehiclePricingHint = computed(() => {
    const vehicle = this.chosenVehicle();
    if (!vehicle) return '';

    const cbm = this.chillerProfile() ? vehicle.chiller_size_cbm : vehicle.truck_size_cbm;
    const size = cbm == null ? 'Truck size not set' : `${cbm} CBM`;
    return `${size} · ${this.pricingClassName() ?? 'Truck class not set'}`;
  });

  protected readonly assignedDriver = computed(() => {
    const vehicle = this.chosenVehicle();

    if (!vehicle?.driver_id) return null;

    return { id: vehicle.driver_id, name: vehicle.driver_name ?? 'the assigned driver' };
  });

  private readonly usingDesignatedDriver = computed(() => this.assignedDriver()?.id === this.driverId());

  protected readonly vehicleLabel = computed(() => this.chosenVehicle()?.plate ?? 'this truck');

  private resetting = false;
  private suggestedDriverId: string | null = null;

  protected keepAssigned(): void {
    const assigned = this.assignedDriver();

    if (assigned === null) return;

    this.form.controls.driver_id.setValue(assigned.id);
    this.form.controls.driver_id.markAsPristine();
    this.suggestedDriverId = assigned.id;
    this.swapping.set(false);
  }

  private readonly truckClass = computed(() => {
    const vehicle = this.chosenVehicle();
    const trip = this.trip();
    const saved = trip?.vehicle_id === this.vehicleId() ? trip : null;
    const chiller = this.chillerProfile();
    return {
      category: this.truckCategoryId() || (vehicle ? vehicle.truck_category_id ?? null : saved?.truck_category_id ?? null),
      size: chiller?.truck_size_id ?? (vehicle ? vehicle.truck_size_id ?? null : saved?.truck_size_id ?? null),
    };
  });
  protected readonly selectableZones = computed(() => pricingZonesForClass(this.zones(), this.truckClass().category));
  private readonly selectedPricingZoneId = computed(() => {
    const id = this.zoneId();
    return id && (!this.zones().length || this.savedZoneOption()?.id === id || this.selectableZones().some((zone) => zone.id === id))
      ? id : null;
  });
  protected readonly sizeRateHint = computed(() => {
    const { size } = this.truckClass();
    if (!this.vehicleId() || this.tripType() === 'stock_transfer' || this.customerPricingOnly() || this.selectedCustomerRate()) return null;

    const brackets = this.selectableZones().flatMap((zone) => zone.brackets ?? []);
    if (!brackets.length || brackets.some((bracket) => !bracket.truck_size_id || bracket.truck_size_id === size)) return null;

    return size ? 'This rate card has no line for the selected vehicle’s size.'
      : 'Choose a vehicle with a truck size to use this rate card.';
  });

  protected readonly vehicleClassName = computed(() =>
    this.categoryName(this.chosenVehicle()?.truck_category_id ?? null));
  protected readonly pricingClassName = computed(() => this.categoryName(this.truckClass().category));

  private categoryName(id: string | null): string | null {
    if (id === null) return null;

    const vehicle = this.chosenVehicle();
    return this.truckCategoryDirectory().find((category) => category.id === id)?.name
      ?? (vehicle?.truck_category_id === id ? vehicle.truck_category_name ?? null : null);
  }

  private readonly quoteRequest = computed<QuoteRequest | null>(() => {
    if (!this.open() || !this.canViewPricing() || this.customerHasNoRates() || this.keepBookedCustomerPrice()) return null;

    const truck = this.truckClass();
    const tripType = this.tripType();
    const customerRate = this.selectedCustomerRate();
    const customerPricing = this.customerPricingOnly();
    if (this.bookingCard() && !customerRate) return null;
    const quotedRate = customerRate && (this.bookingCard() || customerPricing || customerRate.zoned || customerRate.route_fuel) ? customerRate : null;
    if (customerPricing && !this.customerRates()?.card?.rates.length) return null;
    if (this.customerPricingMode() === 'location' && !this.selectedRateDestination()?.rates.some((rate) => rate.id === quotedRate?.id)) return null;

    const origin = this.tripOrigin();
    const destination = this.tripDestination();
    const useRoadDistance = tripType !== 'stock_transfer' && this.previewDistance().estimate
      && truck.category && truck.size
      && origin.lat !== null && origin.lng !== null && destination.lat !== null && destination.lng !== null
      && (origin.lat !== destination.lat || origin.lng !== destination.lng);

    return {
      ...(useRoadDistance
        ? { origin: { lat: origin.lat!, lng: origin.lng! }, destination: { lat: destination.lat!, lng: destination.lng! } }
        : { distance_km: this.previewDistance().metres / 1000 }),
      weight_kg: Number(this.weight()) || 0,
      trip_type: tripType,
      truck_category_id: truck.category,
      truck_size_id: truck.size,
      pricing_zone_id: tripType === 'stock_transfer' || customerPricing || customerRate ? null : this.selectedPricingZoneId(),
      ...(customerPricing || quotedRate || this.customerRates()?.card?.rates.length === 0
        ? { customer_id: this.ratesCustomerId() } : {}),
      ...(quotedRate ? { customer_rate_id: quotedRate.id } : {}),
    };
  });

  protected readonly excludedAdditionalZoneId = computed(() => {
    if (this.customTyped() || this.selectedCustomerRate() || this.tripType() === 'stock_transfer') return null;
    const primary = this.selectedPricingZoneId() ?? this.currentPreview()?.zone?.id;
    const zone = this.selectableZones().find(option => option.id === primary);
    return zone?.code?.trim().toUpperCase() === 'D' ? null : primary;
  });
  protected readonly additionalZoneAvailable = computed(() =>
    this.selectableZones().some(zone => zone.id === this.additionalZoneId()));
  protected readonly basePrice = computed(() => {
    if (this.customTyped()) return this.cents(this.typedPrice());
    const trip = this.trip();
    if (this.keepBookedCustomerPrice() && trip?.price_cents != null) {
      return trip.price_cents - (trip.additional_zone_cents ?? 0);
    }
    const rate = this.selectedCustomerRate();
    return rate && !rate.zoned && !rate.route_fuel ? rate.amount_cents : this.currentPreview()?.cents ?? null;
  });
  private readonly additionalRequest = computed<QuoteRequest | null>(() => {
    const id = this.additionalZoneId();
    if (!this.open() || !this.hasNotes() || !id || !this.additionalZoneAvailable() || id === this.excludedAdditionalZoneId()) return null;
    const truck = this.truckClass();
    return {
      pricing_zone_id: id,
      truck_category_id: truck.category,
      truck_size_id: truck.size,
      weight_kg: Number(this.weight()) || 0,
      distance_km: (this.currentPreview()?.distance_m ?? this.previewDistance().metres) / 1000,
    };
  });
  private readonly additionalResult = toSignal(toObservable(this.additionalRequest).pipe(
    debounceTime(300),
    switchMap(request => request ? this.pricingApi.quote(request).pipe(
      map(quote => {
        const cents = quote.zone?.id === request.pricing_zone_id && quote.zone_pinned ? quote.cents : null;
        return { request, cents, currency: quote.currency, crew: cents == null ? null : quote.crew_defaults };
      }),
      catchError(() => of({ request, cents: null, currency: 'PHP', crew: null })),
    ) : of(null)),
  ));
  protected readonly additionalQuote = computed(() => {
    const result = this.additionalResult();
    return result?.request === this.additionalRequest() ? result : null;
  });
  protected readonly additionalZoneBlocked = computed(() => !!this.additionalZoneId() && this.hasNotes()
    && (this.additionalQuote()?.cents == null || this.basePrice() === null));

  private readonly typedKm = toSignal(this.form.controls.km.valueChanges, {
    initialValue: this.form.controls.km.value,
  });

  private readonly preTripOdometer = toSignal(this.form.controls.pre_trip_odometer_km.valueChanges, {
    initialValue: null,
  });
  private readonly fuelPrice = toSignal(this.form.controls.fuel_price.valueChanges, { initialValue: null });
  private readonly fuelEfficiency = toSignal(this.form.controls.fuel_efficiency.valueChanges, { initialValue: null });

  protected readonly analysisDraft = computed<TripAnalysisDraft>(() => {
    const origin = this.tripOrigin();
    const destination = this.tripDestination();
    const distance = Number(this.typedKm());
    const type = this.tripType();
    const price = this.fuelPrice();
    const trip = this.trip();
    const pinsMoved = trip && (origin.lat !== trip.origin_lat || origin.lng !== trip.origin_lng
      || destination.lat !== trip.destination_lat || destination.lng !== trip.destination_lng);

    return {
      origin: origin.place.trim(),
      origin_lat: origin.lat,
      origin_lng: origin.lng,
      destination: destination.place.trim(),
      destination_lat: destination.lat,
      destination_lng: destination.lng,
      trip_type: type,
      store_ids: this.deliveryStoresEnabled() ? this.stops().map((stop) => stop.store_id) : [],
      pre_trip_odometer_km: this.preTripOdometer(),
      distance_km: distance > 0 && (!pinsMoved || this.form.controls.km.dirty) ? distance : null,
      vehicle_id: this.vehicleId() || null,
      projected_fuel_price_cents: price === null ? null : Math.round(price * 100),
      projected_km_per_litre: this.fuelEfficiency(),
    };
  });

  protected readonly fuelPreview = computed(() => {
    const draft = this.analysisDraft();
    const distance = draft.distance_km;
    const efficiency = draft.projected_km_per_litre;
    if (distance === null || efficiency === null || efficiency <= 0 || !this.form.controls.fuel_efficiency.valid) return null;

    const litres = distance / efficiency;
    const price = draft.projected_fuel_price_cents;
    return {
      distance,
      efficiency,
      litres: Math.round(litres * 100) / 100,
      cost: price === null || !this.form.controls.fuel_price.valid ? null : Math.round(litres * price),
    };
  });

  private readonly previewDistance = computed(() => {
    const km = Number(this.typedKm());
    if (km > 0) return { metres: Math.round(km * 1000), estimate: false };

    const t = this.trip();
    const o = this.tripOrigin();
    const d = this.tripDestination();
    const unmoved =
      t !== null &&
      o.lat === t.origin_lat &&
      o.lng === t.origin_lng &&
      d.lat === t.destination_lat &&
      d.lng === t.destination_lng;

    if (unmoved && !this.form.controls.km.dirty && t.distance_total_m > 0) {
      return { metres: t.distance_total_m, estimate: false };
    }
    if (o.lat === null || o.lng === null || d.lat === null || d.lng === null) {
      return { metres: 0, estimate: false };
    }

    return { metres: straightLineMetres(o.lat, o.lng, d.lat, d.lng), estimate: true };
  });

  private readonly chosenStatus = toSignal(this.form.controls.status.valueChanges, {
    initialValue: this.form.controls.status.value,
  });
  protected readonly enteringPast = computed(() => this.chosenStatus() === 'delivered');
  protected readonly statusHint = computed(() => {
    const started = this.trip()?.dispatched_at;
    if (started) return 'Started traveling ' + fmt.dateTime(started) + '.';
    return this.chosenStatus() === 'in_transit' ? 'Saving records the trip departure.' : '';
  });

  protected readonly showsPayment = computed(() => {
    const t = this.trip();

    return this.enteringPast() && (t?.billed_at ? t.invoice !== null : true);
  });

  protected readonly paidSome = computed(() => (this.trip()?.invoice?.paid_cents ?? 0) > 0);

  protected openInvoice(id: string): void {
    this.open.set(false);
    void this.router.navigate(['/billing', id]);
  }

  protected readonly helpers = signal<string[]>([]);

  protected readonly driverId = toSignal(this.form.controls.driver_id.valueChanges, {
    initialValue: this.form.controls.driver_id.value,
  });

  constructor() {
    this.form.controls.notes.valueChanges.pipe(takeUntilDestroyed()).subscribe(notes => {
      if (!notes.trim() && !this.resetting) this.form.controls.additional_zone_id.setValue('');
    });
    effect(() => {
      const validators = this.tripType() === 'normal' ? Validators.required : null;
      for (const field of [this.form.controls.origin, this.form.controls.destination]) {
        field.setValidators(validators);
        field.updateValueAndValidity({ emitEvent: false });
      }
    });
    effect(() => {
      const control = this.form.controls.custom_price;

      if (this.canPrice() && !this.customerPricingOnly()) control.enable({ emitEvent: false });
      else control.disable({ emitEvent: false });
    });
    effect(() => this.form.get('origin')?.setValue(this.tripOrigin().place));
    effect(() => this.form.get('destination')?.setValue(this.tripDestination().place));

    effect(() => {
      if (this.open() && this.zoneId() && !this.selectedPricingZoneId()) {
        const field = this.form.controls.zone_id;
        field.markAsDirty();
        field.setValue('');
      }
    });
    effect(() => {
      if (this.customerPricingMode() !== 'zone') return;

      const id = this.chosenCustomerRateId();
      if (id && id !== DEFAULT_RATE && id !== this.savedCustomerRate()?.id
        && !this.selectableCustomerRates().some((rate) => rate.id === id)) {
        this.form.controls.customer_rate_id.setValue('');
      }
    });

    allPages((query) => this.vehiclesApi.list(query)).pipe(takeUntilDestroyed()).subscribe((vehicles) => {
      this.vehicles.set(vehicles);
      if (this.open()) this.applyVehicleDriver();
    });
    allPages((query) => this.driversApi.crew(query)).pipe(takeUntilDestroyed()).subscribe((crew) => this.crew.set(crew));

    this.form.controls.vehicle_id.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe((id) => {
        if (this.resetting) return;

        const category = this.form.controls.truck_category_id;
        if (category.pristine) {
          const trip = this.trip();
          category.setValue(id === trip?.vehicle_id ? trip.truck_category_id ?? '' : '');
        }
        this.applyVehicleDriver();
      });

    allPages((query) => this.customersApi.list(query)).pipe(
      catchError(() => of([])),
      takeUntilDestroyed(),
    ).subscribe((customers) => this.customers.set(customers));

    this.form.controls.customer_id.valueChanges
      .pipe(distinctUntilChanged(), takeUntilDestroyed())
      .subscribe((id) => {
        if (!this.resetting && this.customerPricingEnabled()) {
          const trip = this.trip();
          const previous = this.importedRouteLocations;
          if (this.origin() === previous.origin) this.origin.set(BLANK_LOCATION);
          if (this.destination() === previous.destination) this.destination.set(BLANK_LOCATION);
          this.importedRouteLocations = {};
          this.chosenCardId.set(null);
          this.rateDestinationId.set('');
          this.form.controls.customer_rate_id.reset(trip?.customer_id === id ? trip.customer_rate_id ?? DEFAULT_RATE : '');
          if (!trip) {
            this.form.controls.zone_id.reset('');
            this.form.controls.custom_price.reset('');
          }
        }
        for (const name of ['new_customer_name', 'new_customer_contact'] as const) {
          const control = this.form.controls[name];
          control.setValidators(id === NEW_CUSTOMER ? Validators.required : null);
          control.updateValueAndValidity({ emitEvent: false });
        }
      });

    this.form.controls.customer_rate_id.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe((id) => {
        const price = this.form.controls.custom_price;
        if (!this.resetting && id && this.form.controls.customer_rate_id.dirty && this.canPrice() && price.value !== '') {
          price.markAsDirty();
          price.setValue('');
        }
      });

    toObservable(this.open)
      .pipe(
        switchMap((open) => {
          if (!open || !this.canViewPricing()) return of(null);

          this.zoneLoadFailed.set(false);
          return allPages((query) => this.pricingApi.list({ ...query, status: 'active' })).pipe(catchError(() => {
            this.zoneLoadFailed.set(true);
            return of(null);
          }));
        }),
        takeUntilDestroyed(),
      )
      .subscribe((zones) => { if (zones !== null) this.zones.set(zones); });

    toObservable(this.open)
      .pipe(
        switchMap((open) => {
          if (!open || !this.canViewPricing()) return of(null);

          this.truckClassLoadFailed.set(false);
          return this.rateCardApi.truckCategories().pipe(catchError(() => {
            this.truckClassLoadFailed.set(true);
            return of(null);
          }));
        }),
        takeUntilDestroyed(),
      )
      .subscribe((result) => { if (result) this.truckCategoryDirectory.set(result.data); });

    toObservable(this.quoteRequest)
      .pipe(
        debounceTime(300),
        switchMap((request) => {
          if (!request) return of(null);

          return this.pricingApi
            .quote(request)
            .pipe(map((breakdown) => ({ request, breakdown })), catchError(() => of({ request, breakdown: null })));
        }),
        takeUntilDestroyed(),
      )
      .subscribe((quote) => this.preview.set(quote));

    effect(() => {
      if (!this.open()) return;
      const t = this.trip();
      untracked(() => this.initializeDraft(t));
    });

    this.form.controls.payment_status.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe((s) => {
        const control = this.form.controls.paid_amount;
        control.setValidators(s === 'partial' ? [Validators.required, Validators.min(0.01)] : null);
        control.updateValueAndValidity({ emitEvent: false });
      });
  }

  private applyVehicleDriver(): void {
    const assigned = this.assignedDriver();
    const driver = this.form.controls.driver_id;
    if (assigned && (!driver.value || (driver.pristine && driver.value === this.suggestedDriverId))) {
      driver.setValue(assigned.id);
      this.suggestedDriverId = assigned.id;
    }
    this.swapping.set(assigned !== null && driver.value !== assigned.id);
  }

  private initializeDraft(t: Trip | null): void {
    this.categorySubmitted.set(false);
    this.suggestedDriverId = null;
    const stops = t?.delivery_stops ?? [];
    this.stops.set(stops);
    this.tripCategories.set(t?.trip_categories ?? []);
    this.savedStoreIds.set(stops.map((stop) => stop.store_id));
    this.storeSearch.set('');
    this.storeFeedback.set(null);
    this.salaryFeedback.set(null);
    this.origin.set({
      place: t?.origin ?? '',
      lat: t?.origin_lat ?? null,
      lng: t?.origin_lng ?? null,
    });

    this.destination.set({
      place: t?.destination ?? '',
      lat: t?.destination_lat ?? null,
      lng: t?.destination_lng ?? null,
    });

    this.resetting = true;
    this.chosenCardId.set(null);
    this.form.reset({
      origin: t?.origin ?? '',
      destination: t?.destination ?? '',
      weight_kg: t?.weight_kg ?? 0,
      vehicle_id: t?.vehicle_id ?? '',
      truck_category_id: t?.truck_category_id ?? '',
      driver_id: t?.driver_id ?? '',
      scheduled_at: t ? t.scheduled_at.slice(0, 16) : '',
      status: t?.status ?? 'scheduled',
      trip_type: t?.trip_type ?? 'normal',
      warehouse_name: t?.warehouse_name ?? '',
      notes: t?.notes ?? '',
      additional_zone_id: t?.additional_zone_id ?? '',
      delivered_at: '',
      receiver_name: '',
      km: t && t.distance_total_m > 0 ? String(t.distance_total_m / 1000) : '',
      pre_trip_odometer_km: t?.pre_trip_odometer_km ?? null,
      fuel_price: t?.fuel_projection?.price_per_litre_cents != null ? t.fuel_projection.price_per_litre_cents / 100 : null,
      fuel_efficiency: t?.fuel_projection?.km_per_litre ?? null,
      custom_price: t?.manually_priced && t.price_cents !== null ? String((t.price_cents - (t.additional_zone_cents ?? 0)) / 100) : '',
      zone_id: t?.trip_type !== 'stock_transfer' && t?.zone_pinned ? (t.pricing_zone_id ?? '') : '',
      driver_salary: this.pesos(t?.driver_salary_cents),
      helper_salary: this.pesos(t?.helper_salary_cents),
      allowance: this.pesos(t?.allowance_cents),
      toll: this.pesos(t?.toll_cents),
      customer_id: t?.customer_id ?? '',
      customer_rate_id: t ? t.customer_rate_id ?? DEFAULT_RATE : '',
      new_customer_name: '',
      new_customer_contact: '',
      new_customer_address: '',
      payment_status: 'unpaid',
      paid_amount: '',
      paid_on: '',
      payment_method: 'bank_transfer',
      payment_reference: '',
    });

    const known = t?.customer_id;
    if (known && t.customer && !this.customers().some((c) => c.id === known)) {
      this.customers.update((list) => [...list, { id: known, name: t.customer } as Customer]);
    }

    this.resetting = false;

    this.applyVehicleDriver();

    this.helpers.set(t?.helper_ids ?? []);
    this.rateDestinationId.set('');
    this.importedRouteLocations = {};
    this.preview.set(null);
    this.failure.set(null);

    const status = this.form.controls.status;
    if (t?.billed_at && (t.invoice?.paid_cents ?? 0) > 0) status.disable();
    else status.enable();
  }

  protected label(s: StatusValue) {
    return s === 'in_transit' ? 'Traveling (started)' : statusLabel(s);
  }

  protected hasTripCategory(category: string): boolean {
    return this.tripCategories().some((name) => name.toLowerCase() === category.toLowerCase());
  }

  protected selectStockTransfer(): void {
    this.form.controls.trip_type.setValue('stock_transfer');
  }

  protected addTripCategory(value: string): void {
    const category = value.trim().replace(/\s+/g, ' ');
    if (!category || category.length > 48 || this.saving()) return;
    if (category.toLowerCase() === 'stock transfer') this.selectStockTransfer();
    else if (this.tripCategories().length < this.cargoCategoryLimit && !this.hasTripCategory(category)) {
      this.tripCategories.update((categories) => [...categories, category]);
    }
  }

  protected removeTripCategory(category: string): void {
    this.tripCategories.update((categories) => categories.filter((name) => name.toLowerCase() !== category.toLowerCase()));
  }

  protected storeLabel(store: { name: string | null; store_number?: string | null; address: string | null }): string {
    const { name, store_number: number } = store;
    return number && name && number !== name ? `${number} · ${name}` : number || name || store.address || 'Store';
  }

  protected addStop(id: string): void {
    const store = this.availableStores().find((item) => item.id === id);
    if (!store || this.storePickerDisabled()) return;
    this.storeSearch.set('');
    this.setStops([...this.stops(), {
      store_id: store.id,
      name: store.name || store.store_number || store.address || 'Store',
      store_number: store.store_number,
      address: store.address ?? '',
    }]);
  }

  protected stepStore(event: Event, direction: -1 | 1): void {
    if (!this.showStoreResults()) return;
    event.preventDefault();
    const last = this.matchingStores().length - 1;
    const current = this.activeStore();
    const next = current < 0 && direction < 0 ? last : Math.max(0, Math.min(last, current + direction));
    this.activeStore.set(next);
    this.storeResults()?.nativeElement.children[next]?.scrollIntoView?.({ block: 'nearest' });
  }

  protected clearStoreSearch(event: Event): void {
    if (!this.storeSearch()) return;
    event.preventDefault();
    event.stopPropagation();
    this.storeSearch.set('');
  }

  protected selectMatchingStore(event: Event): void {
    event.preventDefault();
    if (!this.showStoreResults()) return;
    const matches = this.matchingStores();
    const store = matches[matches.length === 1 ? 0 : this.activeStore()];
    if (store) this.addStop(store.id);
  }

  protected removeStop(index: number): void {
    this.setStops(this.stops().filter((_, position) => position !== index));
  }

  protected moveStop(index: number, direction: -1 | 1): void {
    this.reorderStops(index, index + direction);
  }

  protected reorderStops(index: number, next: number): void {
    const stops = [...this.stops()];
    if (this.saving() || index === next || next < 0 || next >= stops.length) return;
    moveItemInArray(stops, index, next);
    this.setStops(stops);
  }

  private setStops(stops: DeliveryStop[]): void {
    const previous = this.stops().at(-1);
    const last = stops.at(-1);
    this.stops.set(stops);
    this.storeFeedback.set(null);

    if (!this.editing() && this.deliveryStoresEnabled() && last && previous?.store_id !== last.store_id) {
      const place = last.address.trim() || (last.name !== (last.store_number ?? 'Store') ? last.name.trim() : '');
      if (place && this.destination().place !== place) {
        this.destination.set({ place, lat: null, lng: null });
      }
    }
  }

  protected saveDeliveryStores(): void {
    const trip = this.trip();
    if (!trip || !this.deliveryStoresEnabled() || (trip.trip_type ?? 'normal') !== 'normal' || this.saving() || !this.stopsChanged()) return;

    const storeIds = this.stops().map((stop) => stop.store_id);
    this.saving.set(true);
    this.storeFeedback.set(null);
    this.tripApi.updateDeliveryStores(trip.id, storeIds).subscribe({
      next: (saved) => {
        this.dialog.announceSaved(saved);
        if (!this.open() || this.trip() !== trip) return;
        const stops = saved.delivery_stops ?? [];
        this.stops.set(stops);
        this.savedStoreIds.set(stops.map((stop) => stop.store_id));
        this.storeFeedback.set({ saved: true, message: 'Delivery stores saved.' });
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        if (!this.open() || this.trip() !== trip) return;
        this.storeFeedback.set({ saved: false, message: error.error?.message ?? 'Could not save delivery stores.' });
        this.saving.set(false);
      },
    });
  }

  protected money(cents: number, currency?: string): string {
    return fmt.money(cents, currency);
  }

  protected saveCrewSalaries(): void {
    const trip = this.trip();
    if (trip?.status !== 'delivered' || this.saving()) return;

    const { driver_salary: driver, helper_salary: helpers } = this.form.controls;
    if (!driver.dirty && !helpers.dirty) return;
    this.salaryFeedback.set(null);
    driver.markAsTouched();
    helpers.markAsTouched();
    if (driver.invalid || helpers.invalid) return;

    this.saving.set(true);
    this.tripApi.updateCrewSalaries(trip.id, this.salaryPayload()).subscribe({
      next: (saved) => {
        this.dialog.announceSaved(saved);
        if (!this.open() || this.trip() !== trip) return;
        driver.reset(this.pesos(saved.driver_salary_cents));
        helpers.reset(this.pesos(saved.helper_salary_cents));
        this.costsPanel()?.refreshIfShown();
        this.historyPanel()?.refreshIfShown();
        this.salaryFeedback.set({ saved: true, message: 'Crew salaries saved.' });
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        if (!this.open() || this.trip() !== trip) return;
        this.salaryFeedback.set({ saved: false, message: error.error?.message ?? 'Could not save crew salaries.' });
        this.saving.set(false);
      },
    });
  }

  private salaryPayload(): Pick<TripPayload, 'driver_salary_cents' | 'helper_salary_cents'> {
    const { driver_salary: driver, helper_salary: helpers } = this.form.controls;
    return {
      ...(!this.editing() || driver.dirty ? { driver_salary_cents: this.cents(driver.value) } : {}),
      ...(!this.editing() || helpers.dirty ? { helper_salary_cents: this.cents(helpers.value) } : {}),
    };
  }

  private pesos(cents: number | null | undefined): string {
    return cents === null || cents === undefined ? '' : String(cents / 100);
  }

  private cents(raw: string): number | null {
    const typed = String(raw ?? '').trim();

    return typed === '' ? null : Math.round(Number(typed) * 100);
  }

  private kmPayload(raw: string): { distance_total_m?: number } {
    const km = Number(String(raw ?? '').trim());

    if (!this.form.controls.km.dirty) return {};
    if (!(km > 0)) return this.trip() ? { distance_total_m: 0 } : {};

    return { distance_total_m: Math.round(km * 1000) };
  }

  private pricePayload(typed: string): { price_cents?: number | null } {
    if (!this.canPrice() || !this.form.controls.custom_price.dirty) return {};

    const cents = this.cents(typed);

    if (cents === null) return this.manuallyPriced() ? { price_cents: null } : {};

    return { price_cents: cents };
  }

  private paymentPayload(raw: ReturnType<TripForm['form']['getRawValue']>): Partial<TripPayload> {
    if (!this.showsPayment() || !this.canBill() || raw.payment_status === 'unpaid') return {};

    return {
      payment_status: raw.payment_status,
      paid_cents:
        raw.payment_status === 'partial' ? Math.round(Number(raw.paid_amount) * 100) : null,
      paid_on: raw.paid_on || null,
      payment_method: raw.payment_method,
      payment_reference: raw.payment_reference.trim() || null,
    };
  }

  protected errorFor(name: string): string | null {
    const c = this.form.get(name);
    if (!c || c.valid || !(c.touched || c.dirty)) return null;
    if (c.hasError('required')) return 'This field is required.';
    if (name === 'notes') return 'Use up to 2,000 characters.';
    if (name === 'pre_trip_odometer_km') return 'Enter a whole number from 0 to 9,999,999.';
    if (name === 'fuel_price') return 'Enter ₱0.01 to ₱1,000 with up to two decimal places.';
    if (name === 'fuel_efficiency') return 'Enter 0.10 to 100 km/L with up to two decimal places.';
    if (c.hasError('min')) return 'Must be greater than zero.';
    if (c.hasError('max')) return 'Must be at most ₱1,000,000.';
    return 'Check this value.';
  }

  protected reset(): void {
    this.saving.set(false);
    this.form.markAsPristine();
    this.form.markAsUntouched();
  }

  protected pickVehicle(id: string): void {
    const { vehicle_id, fuel_efficiency } = this.form.controls;
    if (vehicle_id.value && vehicle_id.value !== id && fuel_efficiency.value !== null) {
      fuel_efficiency.markAsDirty();
      fuel_efficiency.setValue(null);
    }
    vehicle_id.markAsDirty();
    vehicle_id.setValue(id);
  }

  protected useSuggestedFuel(fuel: TripFuelSuggestion): void {
    const { fuel_price, fuel_efficiency } = this.form.controls;
    if (fuel_price.value === null && fuel.price_per_litre_cents !== null) {
      fuel_price.markAsDirty();
      fuel_price.setValue(fuel.price_per_litre_cents / 100);
    }
    if (fuel_efficiency.value === null && fuel.km_per_litre !== null) {
      fuel_efficiency.markAsDirty();
      fuel_efficiency.setValue(fuel.km_per_litre);
    }
  }

  protected submit(): void {
    this.categorySubmitted.set(true);
    if (this.form.invalid || this.needsCustomerRate() || this.additionalZoneBlocked() || (this.requiresCargoCategory() && !this.hasCargoCategory())) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    const raw = this.form.getRawValue();
    const existing = this.trip();
    const customerRate = this.selectedCustomerRate();
    const price = this.customerPricingOnly() ? {} : this.pricePayload(raw.custom_price);
    const zoneId = this.selectedPricingZoneId();
    const replaceBookedCustomerRate = !this.customerPricingEnabled() && !!existing?.customer_rate_id
      && this.form.controls.zone_id.dirty && zoneId !== null;

    const origin = this.tripOrigin();
    const destination = this.tripDestination();

    const payload: TripPayload = {
      ...(raw.customer_id === NEW_CUSTOMER
        ? {
            new_customer: {
              name: raw.new_customer_name.trim(),
              contact: raw.new_customer_contact.trim(),
              address: raw.new_customer_address.trim() || null,
            },
          }
        : { customer_id: raw.customer_id || null }),
      origin: origin.place,
      origin_lat: origin.lat,
      origin_lng: origin.lng,
      destination: destination.place,
      destination_lat: destination.lat,
      destination_lng: destination.lng,
      cargo: this.tripCategories().join(', ')
        || (raw.trip_type === 'stock_transfer' ? TRIP_TYPE_LABELS.stock_transfer : existing?.cargo ?? ''),
      trip_categories: this.tripCategories(),
      weight_kg: Number(raw.weight_kg),
      driver_id: raw.driver_id || null,
      helper_ids: this.helpers().filter((id) => id !== raw.driver_id),
      vehicle_id: raw.vehicle_id || null,
      ...(this.canViewPricing() && (this.form.controls.truck_category_id.dirty
        || (existing && existing.vehicle_id !== raw.vehicle_id && this.chosenVehicle() !== null))
        ? { truck_category_id: this.truckClass().category } : {}),
      status: raw.status,
      trip_type: raw.trip_type,
      ...(!existing || this.form.controls.notes.dirty ? { notes: raw.notes.trim() || null } : {}),
      ...(!existing || this.form.controls.additional_zone_id.dirty || this.form.controls.notes.dirty
        ? { additional_zone_id: raw.notes.trim() ? raw.additional_zone_id || null : null } : {}),
      ...(raw.trip_type === 'special' && (!existing || this.form.controls.warehouse_name.dirty)
        ? { warehouse_name: raw.warehouse_name.trim() || null } : {}),
      ...(this.deliveryStoresEnabled() && this.stopsChanged() ? { store_ids: this.stops().map((stop) => stop.store_id) } : {}),
      scheduled_at: new Date(raw.scheduled_at).toISOString(),
      ...(raw.status === 'delivered' && existing?.status !== 'delivered'
        ? {
            delivered_at: raw.delivered_at ? new Date(raw.delivered_at).toISOString() : null,
            receiver_name: raw.receiver_name || null,
          }
        : {}),
      eta: existing?.eta ?? null,
      ...this.kmPayload(raw.km),
      ...(!existing || this.form.controls.pre_trip_odometer_km.dirty
        ? { pre_trip_odometer_km: raw.pre_trip_odometer_km } : {}),
      ...(this.form.controls.fuel_price.dirty
        ? { projected_fuel_price_cents: raw.fuel_price === null ? null : Math.round(raw.fuel_price * 100) } : {}),
      ...(this.form.controls.fuel_efficiency.dirty ? { projected_km_per_litre: raw.fuel_efficiency } : {}),
      ...(!customerRate || price.price_cents != null ? price : {}),
      ...(price.price_cents == null && raw.trip_type !== 'stock_transfer'
        && (replaceBookedCustomerRate || this.customerPricingOnly() || this.form.controls.customer_rate_id.dirty)
        ? { customer_rate_id: this.customerPricingOnly() ? this.currentPreview()?.customer_rate_id : customerRate?.id ?? null } : {}),
      ...(!customerRate && !this.customerPricingOnly() && raw.trip_type !== 'stock_transfer' && this.form.controls.zone_id.dirty
        ? { pricing_zone_id: zoneId } : {}),
      ...this.salaryPayload(),
      ...(!existing || this.form.controls.allowance.dirty ? { allowance_cents: this.cents(raw.allowance) } : {}),
      toll_cents: this.cents(raw.toll),
      ...this.paymentPayload(raw),
    };

    const request = existing
      ? this.tripApi.update(existing.id, payload)
      : this.tripApi.create(payload);

    request.subscribe({
      next: (saved) => {
        this.saving.set(false);
        const added = saved.customer_id;
        if (added && saved.customer && !this.customers().some((c) => c.id === added)) {
          this.customers.update((list) =>
            [...list, { id: added, name: saved.customer } as Customer].sort((a, b) =>
              a.name.localeCompare(b.name),
            ),
          );
        }
        this.dialog.announceSaved(saved);
        this.open.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.saving.set(false);
        this.failure.set(
          error.error?.errors?.customer_rate_id?.[0] ?? error.error?.errors?.pre_trip_odometer_km?.[0] ?? error.error?.message
            ?? `The server refused that request (${error.status}).`,
        );
      },
    });
  }
}
