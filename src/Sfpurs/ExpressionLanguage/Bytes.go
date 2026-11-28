package bytesffi

import (
	"math"
	"strconv"
	"strings"
)

func ByteLength(s string) int64 {
	return int64(len(s))
}

func ByteAt(i int64, s string) int64 {
	if i < 0 || i >= int64(len(s)) {
		return -1
	}
	return int64(s[i])
}

func ByteSlice(start int64, end int64, s string) string {
	n := int64(len(s))
	if start < 0 {
		start = 0
	}
	if end > n {
		end = n
	}
	if end <= start {
		return ""
	}
	return s[start:end]
}

func IndexOfFrom(needle string, from int64, s string) int64 {
	n := int64(len(s))
	if from < 0 || from > n {
		return -1
	}
	idx := strings.Index(s[from:], needle)
	if idx < 0 {
		return -1
	}
	return from + int64(idx)
}

func NormalizeWs(s string) string {
	n := len(s)
	needsCopy := false
	for i := 0; i < n; i++ {
		switch s[i] {
		case '\r', '\n', '\t', '\v', '\f':
			needsCopy = true
		}
		if needsCopy {
			break
		}
	}
	if !needsCopy {
		return s
	}
	buf := []byte(s)
	for i := 0; i < n; i++ {
		switch buf[i] {
		case '\r', '\n', '\t', '\v', '\f':
			buf[i] = ' '
		}
	}
	return string(buf)
}

func JoinStrings(parts []string) string {
	return strings.Join(parts, "")
}

func ParseFloatRaw(s string) float64 {
	v, _ := strconv.ParseFloat(s, 64)
	return v
}

func FormatPhpFloat(n float64) string {
	if math.IsNaN(n) {
		return "NAN"
	}
	if math.IsInf(n, 1) {
		return "INF"
	}
	if math.IsInf(n, -1) {
		return "-INF"
	}
	abs := math.Abs(n)
	if abs != 0 && (abs < 1e-4 || abs >= 1e14) {
		s := strconv.FormatFloat(n, 'E', -1, 64)
		eIdx := strings.IndexByte(s, 'E')
		mant := s[:eIdx]
		expPart := s[eIdx+1:]
		if !strings.ContainsRune(mant, '.') {
			mant += ".0"
		}
		sign := expPart[:1]
		digits := strings.TrimLeft(expPart[1:], "0")
		if digits == "" {
			digits = "0"
		}
		return mant + "E" + sign + digits
	}
	s := strconv.FormatFloat(n, 'f', -1, 64)
	if !strings.ContainsRune(s, '.') {
		return s + ".0"
	}
	return s
}

func ParseInt64(s string) int64 {
	v, _ := strconv.ParseInt(s, 10, 64)
	return v
}

func IsInt64String(s string) bool {
	_, err := strconv.ParseInt(s, 10, 64)
	return err == nil
}

func ByteToCharStr(b int64) string {
	return string([]byte{byte(b & 0xFF)})
}
