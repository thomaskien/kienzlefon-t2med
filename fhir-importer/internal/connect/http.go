package connect

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"strings"
	"time"
)

// Fetch returns one raw upstream page. Patient data and pagination are interpreted by the importer.
func Fetch(ctx context.Context, req Request, key string, dial func(context.Context, string, string) (net.Conn, error)) ([]byte, error) {
	if key == "" || req.Token == "" || len(req.Token) > 65536 || strings.ContainsAny(req.Token, "\r\n") ||
		req.TimeoutSeconds < 1 || req.TimeoutSeconds > 120 {
		return nil, Failure("config")
	}
	base, err := BaseURL(req.BaseURL)
	if err != nil {
		return nil, Failure("config")
	}
	target, err := ResolvePage(base, req.PageURL, base)
	if err != nil {
		return nil, Failure("invalid_data")
	}
	client, err := makeClient(req, dial)
	if err != nil {
		return nil, Failure("config")
	}
	defer client.CloseIdleConnections()
	return getPage(ctx, client, target, req, key)
}

func makeClient(cfg Request, dial func(context.Context, string, string) (net.Conn, error)) (*http.Client, error) {
	tlsConfig := &tls.Config{MinVersion: tls.VersionTLS12, InsecureSkipVerify: cfg.TLSVerify != nil && !*cfg.TLSVerify} // #nosec G402 -- explicit opt-out is part of the request schema.
	if cfg.CAFile != "" {
		if cfg.TLSVerify != nil && !*cfg.TLSVerify {
			return nil, errors.New("CA with disabled verification")
		}
		pem, err := os.ReadFile(cfg.CAFile)
		if err != nil {
			return nil, err
		}
		roots, err := x509.SystemCertPool()
		if err != nil || roots == nil {
			roots = x509.NewCertPool()
		}
		if !roots.AppendCertsFromPEM(pem) {
			return nil, errors.New("invalid CA")
		}
		tlsConfig.RootCAs = roots
	}
	dialContext := (&net.Dialer{Timeout: time.Duration(cfg.TimeoutSeconds) * time.Second, KeepAlive: 30 * time.Second}).DialContext
	if dial != nil {
		dialContext = dial
	}
	transport := &http.Transport{
		Proxy:                 nil,
		TLSClientConfig:       tlsConfig,
		DialContext:           dialContext,
		TLSHandshakeTimeout:   time.Duration(cfg.TimeoutSeconds) * time.Second,
		ResponseHeaderTimeout: time.Duration(cfg.TimeoutSeconds) * time.Second,
		ForceAttemptHTTP2:     true,
	}
	return &http.Client{
		Transport: transport,
		Timeout:   time.Duration(cfg.TimeoutSeconds) * time.Second,
		CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}, nil
}

func getPage(ctx context.Context, client *http.Client, u *url.URL, cfg Request, key string) ([]byte, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
	if err != nil {
		return nil, Failure("invalid_data")
	}
	req.Header.Set("X-API-Key", key)
	req.Header.Set("Authorization", "Bearer "+cfg.Token)
	req.Header.Set("Accept", "application/fhir+json")
	req.Header.Set("X-TreatWarningAsError", "true")
	req.Header.Set("X-FHIR-Profile", "https://fhir.t2med.de/StructureDefinition/FhirApiPatient|1.0.0")
	req.Header.Set("User-Agent", "kienzlefon-t2med")
	resp, err := client.Do(req)
	if err != nil {
		return nil, Failure("network")
	}
	defer resp.Body.Close()
	if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		return nil, Failure("auth")
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		if resp.StatusCode >= 500 {
			return nil, Failure("network")
		}
		return nil, Failure("invalid_data")
	}
	lr := &io.LimitedReader{R: resp.Body, N: MaxPageBytes + 1}
	body, err := io.ReadAll(lr)
	if err != nil {
		return nil, Failure("network")
	}
	if len(body) > MaxPageBytes {
		return nil, Failure("limit")
	}
	return body, nil
}
