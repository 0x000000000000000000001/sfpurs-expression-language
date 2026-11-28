FROM dunglas/frankenphp:builder

ENV GODEBUG=cgocheck=0

RUN install-php-extensions mbstring

# 1. Copy gopurs-generated Go packages
COPY output/go.mod /sfpurs/gopurs-output/
COPY output/gopurs_runtime /sfpurs/gopurs-output/gopurs_runtime
COPY output/purescript /sfpurs/gopurs-output/purescript
RUN cd /sfpurs/gopurs-output && go mod tidy

# 2. Copy our thin FrankenPHP Go extension wrapper and run extension-init
COPY ext /sfpurs/ext
WORKDIR /sfpurs/ext
RUN GEN_STUB_SCRIPT=/usr/local/lib/php/build/gen_stub.php frankenphp extension-init sfpurs_el.go

# 3. Link our extension into FrankenPHP and build the custom binary
WORKDIR /go/src/app/caddy
RUN go mod edit \
      -require=github.com/sfpurs/expression-language-ext@v0.0.0 \
      -replace=github.com/sfpurs/expression-language-ext=/sfpurs/ext \
      -replace=gopurs/output=/sfpurs/gopurs-output && \
    sed -i 's|_ "github.com/dunglas/frankenphp/caddy"|_ "github.com/dunglas/frankenphp/caddy"\n\t_ "github.com/sfpurs/expression-language-ext"|' /go/src/app/caddy/frankenphp/main.go && \
    ../go.sh mod tidy && \
    cd /go/src/app/caddy/frankenphp && \
    GOBIN=/usr/local/bin ../../go.sh install -ldflags "-w -s" && \
    frankenphp php-cli -r 'echo sfpurs_el_ping("frankenphp"), "\n";'

WORKDIR /workspace
