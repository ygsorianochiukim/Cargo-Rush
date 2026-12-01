import { z } from "zod";

export const cutoffSchema = z.object({ start: z.iso.date(), end: z.iso.date(), billing_to: z.iso.date() });
export const fuelRow = z.object({
  date: z.iso.date(),
  cdo_cents: z.number().int().min(1).max(100000),
  butuan_cents: z.number().int().min(1).max(100000),
});
export const fuelOverview = z.object({ data: cutoffSchema.extend({
  billing_from: z.iso.date(),
  reminder_on: z.iso.date(),
  approved_prices: z.array(fuelRow),
  submitted_prices: z.array(fuelRow),
  pending_count: z.number().int().nonnegative(),
  approved_changes_count: z.number().int().nonnegative(),
  review_url: z.url().nullable(),
}) });

type Market = "CDO" | "Butuan";
type Subject = "latest" | "prices" | "schedule" | "review";

export interface FuelQuestion {
  subject: Subject;
  date?: string;
  cutoff?: string;
  market?: Market;
}

export function fuelQuestion(content: string, previous?: FuelQuestion): FuelQuestion | null {
  const text = content.toLowerCase().replace(/<@!?\d+>/g, "").trim();
  const cutoff = /\bcutoff\s+(\d{4}-\d{2}-\d{2})\b/.exec(text)?.[1];
  const date = cutoff ? undefined : /\b\d{4}-\d{2}-\d{2}\b/.exec(text)?.[0];
  const cdo = /\b(?:cdo|cagayan de oro)\b/.test(text);
  const butuan = /\bbutuan\b/.test(text);
  const market = cdo === butuan ? undefined : cdo ? "CDO" : "Butuan";
  const schedule = /\b(?:when|deadline|schedule|window|reminder)\b|\b(?:when do we bill|billing date|billing due)\b/.test(text);
  const review = /\b(?:approve|approved|approval|review|pending|status|changes|history|applied)\b/.test(text);
  const latest = /\b(?:latest|recent|newest|current)\b/.test(text);
  const prices = /\b(?:fuel|diesel|price|prices|pricing|rate|rates|how much|table)\b/.test(text);

  if (schedule) return { subject: "schedule", cutoff: cutoff ?? date ?? previous?.cutoff };
  if (review) return { subject: "review", cutoff: cutoff ?? date ?? previous?.cutoff };
  if (latest) return { subject: "latest", market };
  if (cutoff || date || prices) return { subject: "prices", date, cutoff, market: market ?? (date ? previous?.market : undefined) };
  if (market || (previous && /\b(?:both|other city|how about|what about|and)\b/.test(text))) {
    return { ...previous, subject: previous?.subject === "prices" ? "prices" : "latest", market };
  }
  return null;
}

type Overview = z.infer<typeof fuelOverview>["data"];

export function fuelAnswer(question: FuelQuestion, data: Overview): string {
  const cutoff = `${data.start} to ${data.end}`;
  if (question.subject === "schedule") {
    return `For the **${cutoff}** cutoff, the billing window is **${data.billing_from} to ${data.billing_to}**. The Discord reminder is scheduled for **${data.reminder_on}** (Manila time).`;
  }
  const link = data.review_url ? `[Open Fuel pricing history](${data.review_url})` : "Open **Billing → Fuel pricing history**.";
  if (question.subject === "review") {
    return `**Fuel review · ${cutoff}**\nPending uploads: **${data.pending_count}**\nInvoice price changes from the latest approval: **${data.approved_changes_count}**\n${link}`;
  }
  const format = (rows: Overview["approved_prices"], title: string): string | null => {
    const selected = question.subject === "latest" ? rows.slice(0, 1) : rows;
    if (!selected.length) return null;
    const prices = selected.map((row) => {
      const cells = [];
      if (question.market !== "Butuan") cells.push(`CDO ₱${(row.cdo_cents / 100).toFixed(2)}/L`);
      if (question.market !== "CDO") cells.push(`Butuan ₱${(row.butuan_cents / 100).toFixed(2)}/L`);
      return `${row.date} · ${cells.join(" · ")}`;
    });
    return `**${title}**\n${prices.join("\n")}`;
  };
  const lines = [
    format(data.approved_prices, "Approved diesel prices"),
    format(data.submitted_prices, "Submitted diesel prices · awaiting review"),
  ].filter((line): line is string => line !== null);
  if (!lines.length) lines.push(`No recorded diesel prices for **${question.date ?? cutoff}**.`);
  return [...lines, link].join("\n\n");
}
