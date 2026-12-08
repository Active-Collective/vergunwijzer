import time
from contextvars import ContextVar


class RequestBudgetExceeded(TimeoutError):
    pass


_deadline = ContextVar("quickscan_request_deadline", default=None)
_request_state = ContextVar("quickscan_request_state", default=None)


def start_request_budget(seconds):
    return (
        _deadline.set(time.monotonic() + seconds),
        _request_state.set({
            "caches": {},
            "counters": {},
            "phase_durations_seconds": {},
        }),
    )


def reset_request_budget(token):
    deadline_token, state_token = token
    _request_state.reset(state_token)
    _deadline.reset(deadline_token)


def remaining_request_seconds():
    deadline = _deadline.get()
    if deadline is None:
        return None

    return max(0.0, deadline - time.monotonic())


def request_budget_available(minimum_seconds=0):
    remaining = remaining_request_seconds()

    return remaining is None or remaining > minimum_seconds


def bounded_duration(seconds, reserve_seconds=0):
    remaining = remaining_request_seconds()
    if remaining is None:
        return seconds

    available = remaining - reserve_seconds
    if available <= 0:
        raise RequestBudgetExceeded("QuickScan upstream request budget exhausted")

    return min(seconds, available)


def request_cache(namespace):
    state = _request_state.get()
    if state is None:
        return {}

    return state["caches"].setdefault(namespace, {})


def increment_request_counter(name, amount=1):
    state = _request_state.get()
    if state is None:
        return

    counters = state["counters"]
    counters[name] = counters.get(name, 0) + amount


def record_phase_duration(name, seconds):
    state = _request_state.get()
    if state is None:
        return

    durations = state["phase_durations_seconds"]
    durations[name] = round(durations.get(name, 0.0) + seconds, 3)


def get_request_metrics():
    state = _request_state.get()
    if state is None:
        return {
            "counters": {},
            "phase_durations_seconds": {},
        }

    return {
        "counters": dict(state["counters"]),
        "phase_durations_seconds": dict(state["phase_durations_seconds"]),
    }


def bounded_timeout(timeout):
    remaining = remaining_request_seconds()
    if remaining is None:
        return timeout

    if remaining <= 0:
        raise RequestBudgetExceeded("QuickScan upstream request budget exhausted")

    connect, read = timeout
    return min(connect, remaining), min(read, remaining)


def bounded_sleep(seconds):
    remaining = remaining_request_seconds()
    if remaining is not None and remaining <= seconds:
        raise RequestBudgetExceeded("QuickScan upstream request budget exhausted")

    time.sleep(seconds)
