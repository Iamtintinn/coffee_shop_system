import * as React from "react"
import { createRoot } from "react-dom/client"

import {
  PaymentBreakdownChart,
  type PaymentBreakdownDatum,
} from "@/components/ui/payment-breakdown-chart"
import "./payment-breakdown.css"

declare global {
  interface Window {
    __PAYMENT_BREAKDOWN__?: PaymentBreakdownDatum[]
  }
}

const rootEl = document.getElementById("payment-breakdown-root")

if (rootEl) {
  const data = Array.isArray(window.__PAYMENT_BREAKDOWN__)
    ? window.__PAYMENT_BREAKDOWN__
    : []

  createRoot(rootEl).render(
    <React.StrictMode>
      <PaymentBreakdownChart data={data} />
    </React.StrictMode>,
  )
}
