package connect

import (
	"errors"
	"net/url"
	"path"
	"strconv"
	"strings"
)

func BaseURL(raw string) (*url.URL, error) {
	u, err := url.Parse(raw)
	if err != nil || u.Scheme != "https" || u.Hostname() == "" || u.User != nil || u.ForceQuery || u.RawQuery != "" || u.Fragment != "" {
		return nil, errors.New("invalid base URL")
	}
	if u.Port() != "" {
		if _, err := strconv.ParseUint(u.Port(), 10, 16); err != nil {
			return nil, errors.New("invalid port")
		}
	}
	if invalidPath(u) {
		return nil, errors.New("invalid base path")
	}
	u.Path = strings.TrimSuffix(u.Path, "/")
	u.RawPath = ""
	return u, nil
}

func ResolvePage(current *url.URL, reference string, base *url.URL) (*url.URL, error) {
	rel, err := url.Parse(reference)
	if err != nil || rel.User != nil || rel.Fragment != "" {
		return nil, errors.New("invalid next URL")
	}
	next := current.ResolveReference(rel)
	if next.Scheme != "https" || !strings.EqualFold(next.Hostname(), base.Hostname()) || effectivePort(next) != effectivePort(base) || next.User != nil || next.Fragment != "" {
		return nil, errors.New("foreign next URL")
	}
	query, err := url.ParseQuery(next.RawQuery)
	if err != nil || invalidPath(next) || hasCredentialQuery(query) {
		return nil, errors.New("unsafe next URL")
	}
	basePath := strings.TrimSuffix(base.Path, "/")
	allowed := next.Path == basePath+"/Patient"
	if next.Path == basePath || next.Path == basePath+"/" {
		allowed = hasGetPages(query)
	}
	if !allowed {
		return nil, errors.New("unexpected next path")
	}
	return next, nil
}

func effectivePort(u *url.URL) string {
	if u.Port() != "" {
		return u.Port()
	}
	return "443"
}

func invalidPath(u *url.URL) bool {
	if strings.Contains(u.EscapedPath(), "\\") || strings.Contains(u.Path, "\\") {
		return true
	}
	decoded := u.EscapedPath()
	for i := 0; i < 16; i++ {
		value, err := url.PathUnescape(decoded)
		if err != nil {
			return true
		}
		if value == decoded {
			break
		}
		decoded = value
		if i == 15 {
			return true
		}
	}
	if strings.Contains(decoded, "\\") || strings.Contains(decoded, "//") {
		return true
	}
	if decoded == "" {
		return false
	}
	for _, segment := range strings.Split(decoded, "/") {
		if segment == "." || segment == ".." {
			return true
		}
	}
	return strings.TrimSuffix(path.Clean(decoded), "/") != strings.TrimSuffix(decoded, "/")
}

func hasCredentialQuery(values url.Values) bool {
	for key := range values {
		key = strings.ToLower(strings.ReplaceAll(key, "-", "_"))
		if strings.Contains(key, "token") || strings.Contains(key, "key") || strings.Contains(key, "authorization") || strings.Contains(key, "bearer") || strings.Contains(key, "secret") || strings.Contains(key, "password") {
			return true
		}
	}
	return false
}

func hasGetPages(values url.Values) bool {
	for key := range values {
		if strings.HasPrefix(strings.ToLower(key), "_getpages") {
			return true
		}
	}
	return false
}
