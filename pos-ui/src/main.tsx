import * as React from "react";
import { createRoot } from "react-dom/client";
import { CoffeePourMenu, type CoffeeItem, type CoffeeVessel } from "@/components/ui/coffee-pour-menu";
import "./index.css";

interface PosProduct {
  id: number;
  name: string;
  price: number;
  categoryId: number | string;
  categoryName: string;
}

interface WindowWithPos extends Window {
  __POS_POUR_ITEMS__?: PosProduct[];
  openCustomizationModal?: (id: number, name: string, price: number) => void;
}

const w = window as WindowWithPos;

function money(value: number) {
  return "₱" + value.toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** Pick a vessel + recipe that fits a POS product, based on its name. */
function toCoffeeItem(product: PosProduct): CoffeeItem {
  const n = product.name.toLowerCase();
  let vessel: CoffeeVessel = "cup";
  let layers: CoffeeItem["layers"] = [{ type: "milk", amount: 0.55 }];
  let crema = false;
  let foam: number | undefined;
  let art: CoffeeItem["art"] = "none";
  let blend: number | undefined;

  if (/(espresso|short|ristretto)/.test(n)) {
    vessel = "demitasse";
    layers = [{ type: "espresso", amount: 0.72 }];
    crema = true;
  } else if (/(americano|long black|black)/.test(n)) {
    vessel = "glass-mug";
    layers = [
      { type: "water", amount: 0.54 },
      { type: "espresso", amount: 0.24 },
    ];
    crema = true;
    blend = 0.9;
  } else if (/(cappuccino|capuccino|capucino)/.test(n)) {
    vessel = "cup";
    layers = [
      { type: "espresso", amount: 0.3 },
      { type: "milk", amount: 0.44 },
    ];
    foam = 0.14;
    art = "heart";
  } else if (/(latte|flat white|macchiato)/.test(n)) {
    vessel = "tall-glass";
    layers = [
      { type: "espresso", amount: 0.25 },
      { type: "milk", amount: 0.51 },
    ];
    foam = 0.11;
    blend = 0.15;
  } else if (/(mocha|chocolate|cocoa)/.test(n)) {
    vessel = "tall-glass";
    layers = [
      { type: "espresso", amount: 0.22 },
      { type: "milk", amount: 0.5 },
    ];
    foam = 0.12;
    art = "heart";
  } else if (/(tea|matcha|chai)/.test(n)) {
    vessel = "cup";
    layers = [{ type: "water", amount: 0.6 }];
    blend = 1;
  } else if (/(water|juice|soda|iced)/.test(n)) {
    vessel = "tall-glass";
    layers = [{ type: "water", amount: 0.72 }];
    blend = 1;
  } else if (/(milk|cream|shake|frappe|frapp)/.test(n)) {
    vessel = "glass-mug";
    layers = [{ type: "milk", amount: 0.66 }];
    foam = 0.08;
  }

  return {
    id: String(product.id),
    name: product.name,
    subtitle: `${product.categoryName || "Drink"} · ${money(product.price)}`,
    description: `${product.name} — ${money(product.price)}`,
    vessel,
    layers,
    crema,
    foam,
    art,
    blend,
  };
}

function filterProducts(products: PosProduct[], category: string, query: string): PosProduct[] {
  const q = query.trim().toLowerCase();
  return products.filter((p) => {
    const catMatch = category === "all" || String(p.categoryId) === String(category);
    const searchMatch = !q || p.name.toLowerCase().includes(q);
    return catMatch && searchMatch;
  });
}

function PosPourApp({ products }: { products: PosProduct[] }) {
  const [category, setCategory] = React.useState("all");
  const [query, setQuery] = React.useState("");
  const [selectedId, setSelectedId] = React.useState<string | null>(
    products[0] ? String(products[0].id) : null,
  );

  React.useEffect(() => {
    const search = document.getElementById("posSearch") as HTMLInputElement | null;
    const onSearch = () => setQuery(search?.value ?? "");
    search?.addEventListener("input", onSearch);

    const onCategoryClick = (event: MouseEvent) => {
      const btn = (event.target as HTMLElement | null)?.closest(".cat-btn") as HTMLElement | null;
      if (btn) setCategory(btn.dataset.category ?? "all");
    };
    document.addEventListener("click", onCategoryClick);

    return () => {
      search?.removeEventListener("input", onSearch);
      document.removeEventListener("click", onCategoryClick);
    };
  }, []);

  const visibleProducts = React.useMemo(
    () => filterProducts(products, category, query),
    [products, category, query],
  );

  const items = React.useMemo(() => visibleProducts.map(toCoffeeItem), [visibleProducts]);

  const selected = items.find((i) => i.id === selectedId) ?? items[0] ?? null;
  const activeId = selected?.id;

  React.useEffect(() => {
    if (!activeId) return;
    if (activeId !== selectedId) setSelectedId(activeId);
  }, [activeId, selectedId]);

  const activeProduct = selected ? visibleProducts.find((p) => String(p.id) === selected.id) : undefined;

  const addToOrder = () => {
    if (!activeProduct) return;
    if (typeof w.openCustomizationModal === "function") {
      w.openCustomizationModal(activeProduct.id, activeProduct.name, activeProduct.price);
    }
  };

  if (items.length === 0) {
    return (
      <div className="flex min-h-[220px] w-full flex-col items-center justify-center gap-2 rounded-[24px] border border-dashed border-[#c8a96e]/60 bg-[#f7ecdd]/40 p-8 text-center">
        <p className="text-base font-semibold text-[#3a271d]">No drinks match this filter</p>
        <p className="text-sm text-[#7a5a42]">Try another category or clear the search.</p>
      </div>
    );
  }

  return (
    <div className="w-full">
      <CoffeePourMenu
        items={items}
        value={activeId}
        onValueChange={(id) => setSelectedId(id)}
        className="w-full"
      />
      {selected && activeProduct && (
        <div className="pos-pour-actions">
          <div className="pos-pour-actions-info">
            <div className="pos-pour-actions-name">{selected.name}</div>
            <div className="pos-pour-actions-price">{money(activeProduct.price)} · {activeProduct.categoryName || "Menu"}</div>
          </div>
          <button type="button" className="pos-pour-add-btn" onClick={addToOrder}>
            Add to Order
          </button>
        </div>
      )}
    </div>
  );
}

const rootEl = document.getElementById("pos-pour-root");
if (rootEl) {
  const products = Array.isArray(w.__POS_POUR_ITEMS__) ? w.__POS_POUR_ITEMS__ : [];
  createRoot(rootEl).render(
    <React.StrictMode>
      <PosPourApp products={products} />
    </React.StrictMode>,
  );
}
