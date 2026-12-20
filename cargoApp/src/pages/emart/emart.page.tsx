import { CameraView, useCameraPermissions } from "expo-camera";
import { randomUUID } from "expo-crypto";
import { useRef, useState } from "react";
import {
  Modal,
  Pressable,
  StyleSheet,
  Switch,
  Text,
  TextInput,
  View,
} from "react-native";
import { SafeAreaView } from "react-native-safe-area-context";

import { Screen } from "@/components/screen";
import { Card, PrimaryButton, SkeletonRows } from "@/components/ui/primitives";
import { fmt } from "@/constants/format";
import { Brand, Radius, Spacing } from "@/constants/theme";
import { useApi } from "@/hooks/use-api";
import { api, ApiRequestError } from "@/services/shared/api.service";

interface Product {
  id: string;
  name: string;
  category: string;
  barcode: string | null;
  price_cents: number;
  stock: number;
}

interface CartItem {
  product: Product;
  quantity: number;
}

interface Receipt {
  id: string;
  charged_on: string;
  amount_cents: number;
  items: {
    name: string;
    barcode: string | null;
    quantity: number;
    price_cents: number;
  }[];
}

interface Overview {
  balance_cents: number;
  checkout_enabled: boolean;
  authorization_text: string;
  mart_loan_term?: number | null;
  crew_loan_term?: number | null;
  receipts: Receipt[];
}

interface Checkout {
  checkout_key: string;
  authorization_text: string;
  authorized: true;
  items: { product_id: string; quantity: number; price_cents: number }[];
}

export function EmartPage() {
  const [permission, requestPermission] = useCameraPermissions();
  const [camera, setCamera] = useState(false);
  const [barcode, setBarcode] = useState("");
  const [cart, setCart] = useState<CartItem[]>([]);
  const [approved, setApproved] = useState(false);
  const [looking, setLooking] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [pending, setPending] = useState<Checkout | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [page, setPage] = useState(1);
  const [productName, setProductName] = useState("");
  const [catalogSearch, setCatalogSearch] = useState("");
  const [catalogPage, setCatalogPage] = useState(1);
  const scanConsumed = useRef(false);
  const busy = useRef(false);
  const overview = useApi(
    () => api.envelope<Overview>("me/emart", { page, per_page: 10 }),
    [page],
  );
  const catalog = useApi(
    () => api.envelope<Product[]>("me/emart/products", { search: catalogSearch, page: catalogPage, per_page: 10 }),
    [catalogSearch, catalogPage],
  );
  const catalogLastPage = Number(catalog.data?.meta?.["last_page"] ?? 1);
  const data = overview.data?.data;
  const total = cart.reduce(
    (sum, item) => sum + item.product.price_cents * item.quantity,
    0,
  );
  const locked = looking || submitting || pending !== null;
  const invalidCart = cart.some(
    ({ product, quantity }) => quantity > product.stock,
  );

  function searchProducts() {
    setCatalogPage(1);
    setCatalogSearch(productName.trim());
  }

  function addProduct(product: Product) {
    const existing = cart.find((item) => item.product.id === product.id);
    if (existing) {
      const canAdd = existing.product.price_cents === product.price_cents
        && existing.quantity < Math.min(product.stock, 20);
      setCart(cart.map((item) => item === existing
        ? { product, quantity: existing.quantity + Number(canAdd) }
        : item));
      if (existing.quantity >= product.stock) setError("Check the stock for this item before checkout.");
    } else if (product.stock === 0 || cart.length >= 20) {
      setError(product.stock === 0 ? "This product is out of stock." : "A cart can hold up to 20 different products.");
      return false;
    } else {
      setCart([...cart, { product, quantity: 1 }]);
    }
    setApproved(false);
    return true;
  }

  async function openScanner() {
    setError("");
    try {
      const access = permission?.granted
        ? permission
        : await requestPermission();
      if (!access.granted) {
        setError(
          "Camera access is off. You can enter the package barcode below.",
        );
        return;
      }
      scanConsumed.current = false;
      setCamera(true);
    } catch {
      setError("The camera could not start. Enter the package barcode below.");
    }
  }

  async function addBarcode(value: string) {
    if (busy.current || pending || !value.trim()) return;
    busy.current = true;
    setLooking(true);
    setError("");
    setNotice("");
    try {
      const product = await api.get<Product>("me/emart/product", {
        barcode: value.trim(),
      });
      if (addProduct(product)) setBarcode("");
    } catch (e) {
      setError(
        e instanceof Error ? e.message : "Could not look up this barcode.",
      );
    } finally {
      busy.current = false;
      setLooking(false);
    }
  }

  function scan(value: string) {
    if (scanConsumed.current) return;
    scanConsumed.current = true;
    setCamera(false);
    void addBarcode(value);
  }

  function changeQuantity(item: CartItem, quantity: number) {
    setApproved(false);
    setError("");
    setCart(
      quantity === 0
        ? cart.filter((line) => line !== item)
        : cart.map((line) => (line === item ? { ...line, quantity } : line)),
    );
  }

  async function checkout() {
    if (
      busy.current ||
      (!pending &&
        (!data?.checkout_enabled ||
          !approved ||
          invalidCart ||
          cart.length === 0))
    )
      return;
    busy.current = true;
    setSubmitting(true);
    setError("");
    try {
      const request: Checkout = pending ?? {
        checkout_key: randomUUID(),
        authorization_text: data?.authorization_text ?? "",
        authorized: true,
        items: cart.map(({ product, quantity }) => ({
          product_id: product.id,
          price_cents: product.price_cents,
          quantity,
        })),
      };
      setPending(request);
      const receipt = await api.post<Receipt>("me/emart/checkout", request);
      setPending(null);
      setCart([]);
      setApproved(false);
      setNotice(
        `${fmt.money(receipt.amount_cents)} added to your store balance.`,
      );
      setPage(1);
      overview.reload();
      catalog.reload();
    } catch (e) {
      setError(
        e instanceof Error ? e.message : "Checkout could not be confirmed.",
      );
      if (e instanceof ApiRequestError && e.status < 500 && e.status !== 429) {
        setPending(null);
        setApproved(false);
        overview.reload();
        catalog.reload();
      }
    } finally {
      busy.current = false;
      setSubmitting(false);
    }
  }

  return (
    <Screen title="eMart" subtitle="Employee store" onRefresh={() => {
      overview.reload();
      catalog.reload();
    }}>
      <Card heading="Find by barcode" icon="camera">
        <PrimaryButton
          label="Scan product"
          icon="camera"
          disabled={locked}
          onPress={() => void openScanner()}
        />
        <TextInput
          accessibilityLabel="Package barcode"
          placeholder="Or enter package barcode"
          placeholderTextColor={Brand.inkMuted}
          autoCapitalize="none"
          autoCorrect={false}
          editable={!locked}
          maxLength={64}
          returnKeyType="search"
          onChangeText={setBarcode}
          onSubmitEditing={() => void addBarcode(barcode)}
          value={barcode}
          style={styles.input}
        />
        <PrimaryButton
          label={looking ? "Checking…" : "Add barcode to cart"}
          disabled={locked || !barcode.trim()}
          onPress={() => void addBarcode(barcode)}
        />
      </Card>

      <Card heading="Your cart" icon="shipments">
        {cart.length === 0 ? (
          <Text style={styles.note}>Choose or scan a product to start your cart.</Text>
        ) : null}
        {data && !data.checkout_enabled ? (
          <Text style={styles.note}>Your company has not enabled payroll checkout.</Text>
        ) : null}
        {cart.map((item) => (
          <View key={item.product.id} style={styles.row}>
            <View style={styles.grow}>
              <Text style={styles.name}>{item.product.name}</Text>
              <Text style={styles.note}>
                {fmt.money(item.product.price_cents)} each ·{" "}
                {item.product.stock} in stock
              </Text>
            </View>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={`Remove one ${item.product.name}`}
              disabled={locked}
              onPress={() => changeQuantity(item, item.quantity - 1)}
              style={styles.quantity}
            >
              <Text style={styles.name}>−</Text>
            </Pressable>
            <Text style={styles.name}>{item.quantity}</Text>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={`Add one ${item.product.name}`}
              disabled={
                locked || item.quantity >= Math.min(item.product.stock, 20)
              }
              onPress={() => changeQuantity(item, item.quantity + 1)}
              style={styles.quantity}
            >
              <Text style={styles.name}>+</Text>
            </Pressable>
          </View>
        ))}
        {cart.length > 0 ? (
          <>
            <Text style={styles.total}>{fmt.money(total)}</Text>
            {data?.checkout_enabled && !pending ? (
              <View style={styles.row}>
                <Text style={[styles.note, styles.grow]}>
                  {data.authorization_text}
                </Text>
                <Switch
                  accessibilityLabel={data.authorization_text}
                  value={approved}
                  onValueChange={setApproved}
                />
              </View>
            ) : null}
            {pending && !submitting ? (
              <Text style={styles.note}>
                Checkout could not be confirmed. Retry this same request to
                check its result.
              </Text>
            ) : null}
          </>
        ) : null}
        <PrimaryButton
          label={
            submitting
              ? "Checking out…"
              : pending
                ? "Retry checkout"
                : "Add to utang"
          }
          disabled={
            looking ||
            submitting ||
            (!pending &&
              (cart.length === 0 ||
                !data?.checkout_enabled ||
                !approved ||
                invalidCart))
          }
          onPress={() => void checkout()}
        />
        {error ? (
          <Text style={styles.error} accessibilityRole="alert">
            {error}
          </Text>
        ) : null}
        {notice ? (
          <Text style={styles.notice} accessibilityLiveRegion="polite">
            {notice}
          </Text>
        ) : null}
      </Card>

      <Card heading="Choose a product" icon="tag">
        <View style={styles.row}>
          <TextInput
            accessibilityLabel="Product name"
            placeholder="Search by product name"
            placeholderTextColor={Brand.inkMuted}
            maxLength={120}
            returnKeyType="search"
            value={productName}
            onChangeText={setProductName}
            onSubmitEditing={searchProducts}
            style={[styles.input, styles.grow]}
          />
          <PrimaryButton label="Search" onPress={searchProducts} />
        </View>
        {catalog.loading ? (
          <SkeletonRows count={2} />
        ) : catalog.error ? (
          <>
            <Text style={styles.error} accessibilityRole="alert">{catalog.error.message}</Text>
            <PrimaryButton label="Retry catalog" onPress={catalog.reload} />
          </>
        ) : catalog.data?.data.length ? (
          catalog.data.data.map((product) => (
            <View key={product.id} style={styles.row}>
              <View style={styles.grow}>
                <Text style={styles.name}>{product.name}</Text>
                <Text style={styles.note}>
                  {product.category} · {fmt.money(product.price_cents)} · {product.stock} in stock
                </Text>
              </View>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={`Add ${product.name} to cart`}
                disabled={locked}
                onPress={() => {
                  if (busy.current || pending) return;
                  setError("");
                  setNotice("");
                  addProduct(product);
                }}
                style={[styles.quantity, locked && styles.disabled]}
              >
                <Text style={styles.name}>Add</Text>
              </Pressable>
            </View>
          ))
        ) : (
          <Text style={styles.note}>No in-stock products found.</Text>
        )}
        {!catalog.loading && !catalog.error && (catalogPage > 1 || catalogLastPage > 1) ? (
          <View style={styles.row}>
            <PrimaryButton label="Previous products" disabled={catalogPage <= 1}
              onPress={() => setCatalogPage(catalogPage - 1)} />
            <PrimaryButton label="Next products" disabled={catalogPage >= catalogLastPage}
              onPress={() => setCatalogPage(catalogPage + 1)} />
          </View>
        ) : null}
      </Card>

      <Card heading="Outstanding store balance" icon="wallet">
        {data ? (
          <Text style={styles.total}>{fmt.money(data.balance_cents)}</Text>
        ) : overview.loading ? (
          <SkeletonRows count={1} />
        ) : null}
        <Text style={styles.note}>
          {data?.crew_loan_term
            ? `Crew payroll protects half of take-home pay before debt. With earnings, the remaining Mart balance joins other eligible principal in one loan at 3% flat interest per cutoff for up to ${data.crew_loan_term} cutoffs. Repayments start next cutoff.`
            : data?.mart_loan_term
            ? 'If loans, cash advances, and Mart Utang exceed half of take-home pay before those deductions, the full Mart balance transfers to a loan. Repayments start next cutoff.'
            : 'Payroll can take up to half of each cutoff’s pay after other deductions. The rest carries forward.'}
        </Text>
        {overview.error ? (
          <Text style={styles.error}>{overview.error.message}</Text>
        ) : null}
      </Card>

      <Card heading="Purchase receipts" icon="clipboard">
        {data?.receipts.map((receipt) => (
          <View key={receipt.id} style={styles.receipt}>
            <View style={styles.row}>
              <Text style={[styles.name, styles.grow]}>
                {fmt.date(receipt.charged_on)}
              </Text>
              <Text style={styles.name}>{fmt.money(receipt.amount_cents)}</Text>
            </View>
            {receipt.items.map((item, index) => (
              <Text key={index} style={styles.note}>
                {item.quantity} × {item.name}
              </Text>
            ))}
          </View>
        ))}
        {data?.receipts.length === 0 ? (
          <Text style={styles.note}>No eMart purchases yet.</Text>
        ) : null}
        {Number(overview.data?.meta?.["last_page"] ?? 1) > 1 ? (
          <View style={styles.row}>
            <PrimaryButton
              label="Previous"
              disabled={overview.loading || page <= 1}
              onPress={() => setPage(page - 1)}
            />
            <PrimaryButton
              label="Next"
              disabled={
                overview.loading ||
                page >= Number(overview.data?.meta?.["last_page"])
              }
              onPress={() => setPage(page + 1)}
            />
          </View>
        ) : null}
      </Card>

      {camera ? (
        <Modal visible onRequestClose={() => setCamera(false)}>
          <SafeAreaView style={styles.cameraScreen}>
            <Text style={styles.total}>Scan the package barcode</Text>
            <CameraView
              style={styles.grow}
              facing="back"
              barcodeScannerSettings={{
                barcodeTypes: [
                  "ean13",
                  "ean8",
                  "upc_a",
                  "upc_e",
                  "code128",
                  "code39",
                  "qr",
                ],
              }}
              onBarcodeScanned={({ data: scanned }) => scan(scanned)}
              onMountError={() => {
                setCamera(false);
                setError(
                  "The camera could not start. Enter the package barcode instead.",
                );
              }}
            />
            <PrimaryButton
              label="Close scanner"
              onPress={() => setCamera(false)}
            />
          </SafeAreaView>
        </Modal>
      ) : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  total: { color: Brand.ink, fontSize: 23, fontWeight: "700" },
  name: { color: Brand.ink, fontSize: 15, fontWeight: "600" },
  note: { color: Brand.inkMuted, fontSize: 13, lineHeight: 19 },
  input: {
    minHeight: 46,
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: Radius.control,
    paddingHorizontal: Spacing.three,
    color: Brand.ink,
  },
  row: { flexDirection: "row", alignItems: "center", gap: Spacing.two },
  grow: { flex: 1 },
  disabled: { opacity: 0.5 },
  quantity: {
    minWidth: 44,
    minHeight: 44,
    alignItems: "center",
    justifyContent: "center",
    backgroundColor: Brand.tint,
    borderRadius: Radius.control,
  },
  receipt: {
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderColor: Brand.line,
    paddingBottom: Spacing.two,
  },
  error: { color: Brand.red, fontSize: 13, lineHeight: 19 },
  notice: { color: Brand.success, fontSize: 13, lineHeight: 19 },
  cameraScreen: {
    flex: 1,
    padding: Spacing.four,
    gap: Spacing.three,
    backgroundColor: Brand.surface,
  },
});
