package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"
	"os/exec"
	"path/filepath"

	"kienzlefon/fhir-importer/internal/connect"
)

func readWithConnect(ctx context.Context, request connect.Request) ([]byte, error) {
	executable, err := os.Executable()
	if err != nil {
		return nil, connect.Failure("config")
	}
	payload, err := json.Marshal(request)
	if err != nil {
		return nil, connect.Failure("config")
	}
	cmd := exec.CommandContext(ctx, filepath.Join(filepath.Dir(executable), "kienzlefon-connect"))
	cmd.Stdin = bytes.NewReader(payload)
	out, err := cmd.StdoutPipe()
	if err != nil {
		return nil, connect.Failure("config")
	}
	if err := cmd.Start(); err != nil {
		return nil, connect.Failure("connect_unavailable")
	}
	body, readErr := io.ReadAll(io.LimitReader(out, connect.MaxPageBytes+1))
	if readErr != nil || len(body) > connect.MaxPageBytes {
		_ = cmd.Process.Kill()
	}
	err = cmd.Wait()
	if len(body) > connect.MaxPageBytes {
		return nil, connect.Failure("limit")
	}
	if readErr != nil || ctx.Err() != nil {
		return nil, connect.Failure("network")
	}
	if err != nil {
		var exit *exec.ExitError
		if errors.As(err, &exit) {
			return nil, connect.FromExit(exit.ExitCode())
		}
		return nil, connect.Failure("network")
	}
	return body, nil
}
