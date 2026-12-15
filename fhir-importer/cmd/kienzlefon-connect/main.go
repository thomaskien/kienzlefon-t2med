// kienzlefon-connect is the server-side credential holder for phone book reads.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"

	"kienzlefon/fhir-importer/internal/connect"
)

// A private build supplies the product key. A plain source build fails closed.
var productKey func() string

func main() {
	if productKey == nil {
		os.Exit(connect.Failure("config").ExitCode())
	}
	input := &io.LimitedReader{R: os.Stdin, N: (1 << 20) + 1}
	decoder := json.NewDecoder(input)
	decoder.DisallowUnknownFields()
	var request connect.Request
	var extra json.RawMessage
	if decoder.Decode(&request) != nil || decoder.Decode(&extra) != io.EOF || input.N == 0 {
		os.Exit(connect.Failure("config").ExitCode())
	}
	page, err := connect.Fetch(context.Background(), request, productKey(), nil)
	if err != nil {
		var failure connect.Failure
		if errors.As(err, &failure) {
			os.Exit(failure.ExitCode())
		}
		os.Exit(1)
	}
	if _, err := os.Stdout.Write(page); err != nil {
		os.Exit(1)
	}
}
