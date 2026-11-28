package main

import (
	"fmt"
	"time"

	"gopurs/output/purescript"
)

type workload struct {
	name  string
	expr  string
	names string
	funcs string
}

func bench(iters int, fn func() string) (float64, string) {
	var last string
	for i := 0; i < 500; i++ {
		last = fn()
	}
	best := 1e18
	for run := 0; run < 5; run++ {
		t0 := time.Now()
		for i := 0; i < iters; i++ {
			last = fn()
		}
		us := float64(time.Since(t0).Nanoseconds()) / 1e3 / float64(iters)
		if us < best {
			best = us
		}
	}
	return best, last
}

func main() {
	workloads := []workload{
		{
			name:  "security",
			expr:  `is_granted("ROLE_ADMIN") or (user.isActive() and user.getOrganization().id === resource.ownerId and not resource.isArchived)`,
			names: "user\nresource",
			funcs: "is_granted=is_granted",
		},
		{
			name:  "routing",
			expr:  `request.headers.get("X-Api-Version") in ["v2", "v3"] and request.getPathInfo() matches "#^/api/v[23]/[a-z0-9-]+$#" and (request.isSecure() or env == "dev")`,
			names: "request\nenv",
			funcs: "-",
		},
		{
			name:  "pricing",
			expr:  `(cart.total >= 100 and user?.tier in ["gold", "platinum"]) ? (cart.total * 0.85 - (coupon?.discount ?? 0)) : (cart.total + (shipping?.fee ?? 9.99))`,
			names: "cart\nuser\ncoupon\nshipping",
			funcs: "-",
		},
		{
			name:  "complex",
			expr:  `{sum: (a + b) * (c - d) + 2 ** 3 ** 2, items: [1, 2, 3, 4, 5], ok: (x ?? y ?? "fallback") starts with "fa" and not (z in [10, 20, 30])}`,
			names: "a\nb\nc\nd\nx\ny\nz",
			funcs: "-",
		},
	}

	const iters = 10000
	total := 0.0
	for _, w := range workloads {
		us, out := bench(iters, func() string {
			return purescript.Call_Sfpurs_ExpressionLanguage_Api_compileWithConfig(w.expr, w.names, w.funcs, 0)
		})
		total += us
		fmt.Printf("%-22s | %10.2f μs | ok=%v\n", "compile/"+w.name, us, len(out) > 2 && out[:2] == "O:")
	}
	for _, w := range workloads {
		us, out := bench(iters, func() string {
			return purescript.Call_Sfpurs_ExpressionLanguage_Api_lintWithConfig(w.expr, w.names, w.funcs, 0)
		})
		total += us
		fmt.Printf("%-22s | %10.2f μs | ok=%v\n", "lint/"+w.name, us, out == "O:")
	}
	fmt.Printf("TOTAL (8 ops)          | %10.2f μs\n", total)
}
