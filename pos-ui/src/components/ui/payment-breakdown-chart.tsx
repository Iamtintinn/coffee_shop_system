"use client"

import * as React from "react"
import { LabelList, Pie, PieChart } from "recharts"
import { TrendingUp } from "lucide-react"

import { Badge } from "@/components/ui/badge"
import { Card, CardContent } from "@/components/ui/card"
import {
  ChartConfig,
  ChartContainer,
  ChartTooltip,
  ChartTooltipContent,
} from "@/components/ui/pie-chart"

export type PaymentBreakdownDatum = {
  method: string
  label: string
  color: string
  total: number
  orders: number
}

function money(value: number) {
  return "₱" + value.toLocaleString("en-PH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })
}

export function PaymentBreakdownChart({
  data,
}: {
  data: PaymentBreakdownDatum[]
}) {
  const active = React.useMemo(
    () => data.filter((item) => (Number(item.total) || 0) > 0),
    [data],
  )

  const total = React.useMemo(
    () => active.reduce((sum, item) => sum + (Number(item.total) || 0), 0),
    [active],
  )

  const chartConfig = React.useMemo<ChartConfig>(
    () =>
      Object.fromEntries(
        active.map((item) => [
          item.method,
          { label: item.label, color: item.color },
        ]),
      ),
    [active],
  )

  const chartData = React.useMemo(
    () =>
      active.map((item) => {
        const amount = Number(item.total) || 0
        return {
          method: item.method,
          label: item.label,
          color: item.color,
          amount,
          orders: Number(item.orders) || 0,
          percent: total > 0 ? Number(((amount / total) * 100).toFixed(1)) : 0,
          fill: `var(--color-${item.method})`,
        }
      }),
    [active, total],
  )

  const top = React.useMemo(
    () =>
      active.reduce<PaymentBreakdownDatum | null>(
        (best, item) =>
          !best || Number(item.total) > Number(best.total) ? item : best,
        null,
      ),
    [active],
  )

  const topPercent =
    top && total > 0 ? ((Number(top.total) / total) * 100).toFixed(1) : "0.0"

  if (active.length === 0) {
    return (
      <div className="flex min-h-[220px] flex-col items-center justify-center gap-1 rounded-[22px] border border-dashed border-border/80 bg-muted/30 px-6 text-center">
        <p className="text-sm font-semibold text-foreground">No confirmed payments yet</p>
        <p className="text-xs text-muted-foreground">
          Your payment mix will appear here after the first paid order.
        </p>
      </div>
    )
  }

  return (
    <Card className="border-0 bg-transparent shadow-none">
      <CardContent className="p-0">
        <div className="flex items-center justify-between gap-3">
          <span className="text-[10px] font-bold uppercase tracking-[0.18em] text-muted-foreground">
            Payment mix
          </span>
          {top ? (
            <Badge
              variant="outline"
              className="pb-top-badge shrink-0 gap-1 border-border/70 bg-card/70 px-2.5 py-1 text-[10px] text-foreground"
            >
              <TrendingUp className="h-3 w-3 text-primary" />
              <span>
                Top: {top.label} {topPercent}%
              </span>
            </Badge>
          ) : null}
        </div>

        <div className="pb-layout mt-1">
          <div className="pb-chart-wrap relative mx-auto w-full max-w-[292px]">
          <ChartContainer
            config={chartConfig}
            className="aspect-square w-full [&_.recharts-text]:fill-background"
          >
            <PieChart>
              <ChartTooltip
                content={<ChartTooltipContent nameKey="method" hideLabel />}
              />
              <Pie
                data={chartData}
                dataKey="amount"
                nameKey="method"
                innerRadius={56}
                outerRadius={92}
                cornerRadius={9}
                paddingAngle={4}
                stroke="none"
              >
                <LabelList
                  dataKey="percent"
                  stroke="none"
                  fontSize={9}
                  fontWeight={700}
                  fill="#fffaf4"
                  formatter={(value: number) => `${value}%`}
                />
              </Pie>
            </PieChart>
          </ChartContainer>

          <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
            <span className="text-[9px] font-bold uppercase tracking-[0.2em] text-muted-foreground">
              Total
            </span>
            <strong className="mt-0.5 text-[19px] font-extrabold leading-none tracking-tight text-foreground">
              {money(total)}
            </strong>
            <span className="mt-1 text-[9px] font-medium text-muted-foreground">
              {active.length} {active.length === 1 ? "method" : "methods"}
            </span>
          </div>
          </div>

        <div className="pb-legend mt-2 grid gap-2">
          {chartData.map((item) => (
            <div
              key={item.method}
              className="pb-payment-row flex items-center justify-between gap-3 rounded-[15px] border border-dashed border-border/70 bg-card/60 px-3 py-2"
            >
              <div className="flex min-w-0 items-center gap-2.5">
                <span
                  className="pb-payment-dot h-2.5 w-2.5 shrink-0 rounded-full shadow-[0_0_0_4px_rgba(255,255,255,0.35)]"
                  style={{ backgroundColor: item.color }}
                />
                <div className="min-w-0">
                  <span className="block truncate text-[12px] font-semibold text-foreground">
                    {item.label}
                  </span>
                  <span className="block text-[10px] text-muted-foreground">
                    {item.orders} {item.orders === 1 ? "order" : "orders"}
                  </span>
                </div>
              </div>
              <div className="shrink-0 text-right">
                <span className="block text-[12px] font-bold text-foreground">
                  {money(item.amount)}
                </span>
                <span className="block text-[10px] font-medium text-muted-foreground">
                  {item.percent}%
                </span>
              </div>
            </div>
          ))}
        </div>
        </div>
      </CardContent>
    </Card>
  )
}
