package connect

// Request is passed on stdin. The connector reads one HTTPS page per invocation.
type Request struct {
	BaseURL        string `json:"base_url"`
	PageURL        string `json:"page_url"`
	Token          string `json:"token"`
	TLSVerify      *bool  `json:"tls_verify"`
	CAFile         string `json:"ca_file"`
	TimeoutSeconds int    `json:"timeout_seconds"`
}

const MaxPageBytes = 32 << 20

type Failure string

func (f Failure) Error() string { return string(f) }

// A successful process writes the raw page. Failures carry only an exit status.
var exitCodes = map[Failure]int{"config": 2, "auth": 3, "network": 4, "invalid_data": 5, "limit": 6}

func (f Failure) ExitCode() int {
	if code, ok := exitCodes[f]; ok {
		return code
	}
	return 1
}

func FromExit(code int) Failure {
	for failure, value := range exitCodes {
		if value == code {
			return failure
		}
	}
	return Failure("network")
}
