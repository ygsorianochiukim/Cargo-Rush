import { Pressable, StyleSheet, Text, View } from "react-native";

import { Screen } from "@/components/screen";
import { LinkAdministratorButton } from "@/components/link-administrator-button";
import { Icon } from "@/components/ui/icon";
import { Card } from "@/components/ui/primitives";
import { Brand, Hit, Radius, Spacing } from "@/constants/theme";
import { EmartPage } from "@/pages/emart/emart.page";
import { useSession } from "@/services/identity/session";

export default function Emart() {
  const { me } = useSession();

  if (me?.portal_access?.coop !== true) {
    return (
      <Screen title="eMart" subtitle="Employee store">
        <Card>
          <Text accessibilityRole="header" style={styles.heading}>Coop access required</Text>
          <Text style={styles.body}>Ask the office to grant Coop access to your account, then sign in again.</Text>
        </Card>
      </Screen>
    );
  }
  if (me.can_access_emart) return <EmartPage key={me.id} />;
  const canLink = me?.role === "administrator" && !me.can_access_payroll;

  return (
    <Screen title="eMart" subtitle="Employee store">
      <Card>
        <View style={styles.summary}>
          <View style={styles.storeIcon}>
            <Icon name="shipments" size={24} color={Brand.blue} />
          </View>
          <View style={styles.message}>
            <Text accessibilityRole="header" style={styles.heading}>Active employee record required</Text>
            <Text style={styles.body}>
              {canLink
                ? "Use your administrator sign-in email on your active employee record to unlock eMart."
                : "Ask the office to make sure your account is linked to an active employee record."}
            </Text>
          </View>
        </View>
        <View style={styles.actions}>
          <UnavailableAction label="Scan product" icon="camera" />
          <UnavailableAction label="Add to utang" icon="billing" />
        </View>
        {canLink ? <View style={styles.link}><LinkAdministratorButton /></View> : null}
      </Card>
    </Screen>
  );
}

function UnavailableAction({ label, icon }: { label: string; icon: string }) {
  return (
    <Pressable disabled accessibilityRole="button" accessibilityState={{ disabled: true }} style={styles.action}>
      <Icon name={icon} size={16} color={Brand.inkMuted} />
      <Text style={styles.actionLabel}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  summary: { flexDirection: "row", alignItems: "flex-start", gap: Spacing.three },
  storeIcon: {
    width: Hit.min,
    height: Hit.min,
    borderRadius: Radius.card,
    backgroundColor: Brand.tint,
    alignItems: "center",
    justifyContent: "center",
  },
  message: { flex: 1, gap: Spacing.one },
  heading: { color: Brand.ink, fontSize: 17, fontWeight: "700" },
  body: { color: Brand.inkMuted, fontSize: 14, lineHeight: 20 },
  link: { marginTop: Spacing.three },
  actions: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: Spacing.two,
    marginTop: Spacing.three,
    paddingTop: Spacing.three,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Brand.line,
  },
  action: {
    flexGrow: 1,
    flexBasis: 120,
    minHeight: Hit.min,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: Spacing.one,
    paddingHorizontal: Spacing.two,
    paddingVertical: Spacing.one,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Brand.line,
  },
  actionLabel: { flexShrink: 1, color: Brand.inkMuted, fontSize: 13, fontWeight: "600", textAlign: "center" },
});
