package service

import "context"

// LiveUserTraffic returns a non-destructive snapshot of cumulative per-user
// traffic bytes ([upload, download]) from the running kernel.
func (s *Service) LiveUserTraffic(ctx context.Context) map[int][2]int64 {
	if s == nil || s.kernel == nil {
		return nil
	}
	traffic, _, _, err := s.kernel.GetUserTraffic(ctx)
	if err != nil {
		return nil
	}
	return traffic
}
