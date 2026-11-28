package astffi

import "strings"

func RtrimDots(s string) string {
	return strings.TrimRight(s, ".")
}

func ArrSnoc(s string, a []string) []string {
	return append(a, s)
}
