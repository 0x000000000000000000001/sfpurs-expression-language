module github.com/sfpurs/expression-language-ext

go 1.24

require (
	github.com/dunglas/frankenphp v1.0.0
	gopurs/output v0.0.0
)

replace (
	github.com/dunglas/frankenphp => /go/src/app
	gopurs/output => /sfpurs/gopurs-output
)
