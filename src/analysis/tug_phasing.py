"""Анализ всех попыток архива и построение графика по сохранённой разметке."""

import argparse
import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

from tug_model import ATTEMPTS_PER_RECORDING, PHASES, TugModel, read_sensor, read_sensors


FIGURES = {
    "accelerometer": ("Модуль ускорения", "м/с²"),
    "gyroscope": ("Модуль угловой скорости", "рад/с"),
    "orientation": ("Угол поворота yaw", "рад"),
}


def read_attempts(folder):
    catalog = Path(folder) / "attempts.csv"
    attempts = pd.read_csv(catalog, usecols=["attempt", "start_s", "end_s"])
    if attempts.empty:
        raise ValueError(f"В {catalog} нет попыток.")
    numbers = pd.to_numeric(attempts["attempt"], errors="coerce")
    if not numbers.isin(range(1, ATTEMPTS_PER_RECORDING + 1)).all():
        raise ValueError(f"Номера попыток должны быть от 1 до {ATTEMPTS_PER_RECORDING}.")
    if numbers.duplicated().any():
        raise ValueError("Номера попыток в одном архиве должны быть уникальными.")
    attempts["attempt"] = numbers.astype(int)
    attempts[["start_s", "end_s"]] = attempts[["start_s", "end_s"]].astype(float)
    attempts = attempts.sort_values("attempt")
    start = attempts["start_s"].to_numpy()
    end = attempts["end_s"].to_numpy()
    if not np.isfinite([start, end]).all() or np.any(end <= start):
        raise ValueError("Проверьте начало и конец каждой попытки.")
    if np.any(start[1:] < end[:-1]):
        raise ValueError("Попытки должны идти по порядку и не пересекаться.")
    return attempts.to_dict("records")


def bounds_json(start, end):
    return {
        "start_s": round(float(start), 3),
        "end_s": round(float(end), 3),
        "duration_s": round(float(end - start), 3),
    }


def ordered_predict(model, X):
    """Наиболее вероятная последовательность из всех шести фаз TUG."""
    n, k = len(X), len(PHASES)
    if n < k:
        raise ValueError("Слишком мало окон для выделения шести фаз.")

    columns = [list(model.pipeline.classes_).index(phase) for phase in PHASES]
    log_p = np.log(np.maximum(model.pipeline.predict_proba(X)[:, columns], 1e-15))
    scores = np.full((n, k), -np.inf)
    advance = np.zeros((n, k), dtype=bool)
    scores[0, 0] = log_p[0, 0]

    for i in range(1, n):
        for j in range(min(i + 1, k)):
            stay = scores[i - 1, j]
            move = scores[i - 1, j - 1] if j else -np.inf
            advance[i, j] = move > stay
            scores[i, j] = max(stay, move) + log_p[i, j]

    # Восстанавливаем путь с конца: последняя фаза всегда SIT_DOWN.
    phases = np.empty(n, dtype=object)
    j = k - 1
    for i in range(n - 1, -1, -1):
        phases[i] = PHASES[j]
        if advance[i, j]:
            j -= 1
    return phases


def phase_intervals(centers, phases, start, end):
    """Собрать соседние окна с одинаковой фазой в один интервал."""
    changes = np.flatnonzero(phases[1:] != phases[:-1]) + 1
    transitions = (centers[changes - 1] + centers[changes]) / 2
    edges = [start, *transitions, end]
    names = phases[[0, *changes]]
    return [
        {"phase": str(name), **bounds_json(left, right)}
        for name, left, right in zip(names, edges, edges[1:])
    ]


def sensor_signal(table, sensor, start, end):
    segment = table.loc[table["seconds_elapsed"].between(start, end, inclusive="left")]
    time = segment["seconds_elapsed"].to_numpy()
    if sensor == "orientation":
        values = np.unwrap(segment["yaw"].to_numpy())
    else:
        values = np.linalg.norm(segment[["x", "y", "z"]].to_numpy(), axis=1)
    return time, values


def calc_stats(values, with_cv):
    if len(values) == 0:
        return None
    mean = np.mean(values)
    std = np.std(values)
    q1, q2, q3 = np.quantile(values, [0.25, 0.50, 0.75])
    stats = {
        "mean": mean, "q1": q1, "median": q2, "q3": q3,
        "std": std, "peak": np.max(values),
    }
    result = {name: round(float(value), 3) for name, value in stats.items()}
    if with_cv:
        result["cv_percent"] = None if np.isclose(mean, 0) else round(float(100 * std / mean), 3)
    return result


def detect_attempts(sensors):
    # Активность гироскопа: сглаживание, объединение коротких пауз.
    gyro = sensors["gyroscope"]
    time = gyro["seconds_elapsed"].to_numpy()
    speed = np.linalg.norm(gyro[["x", "y", "z"]].to_numpy(), axis=1)
    activity = pd.Series(speed, index=pd.to_timedelta(time, unit="s"))
    activity = activity.resample("200ms").mean().interpolate().rolling(5, center=True, min_periods=1).mean()
    edges = np.flatnonzero(np.diff(np.r_[False, activity.to_numpy() > 0.22, False]))
    origin = activity.index[0].total_seconds()
    merged = []
    for left, right in edges.reshape(-1, 2) * 0.2 + origin:
        if merged and left - merged[-1][1] <= 1.0:
            merged[-1][1] = right
        else:
            merged.append([left, right])
    start = max(table.seconds_elapsed.iloc[0] for table in sensors.values())
    end = min(table.seconds_elapsed.iloc[-1] for table in sensors.values())
    # Протокол: десять тестов между подготовкой и завершением записи.
    candidates = [(left, right) for left, right in merged
                  if right - left >= 7 and left > start + 1 and right < end - 3]
    if len(candidates) > ATTEMPTS_PER_RECORDING:
        groups = [candidates[i:i + ATTEMPTS_PER_RECORDING]
                  for i in range(len(candidates) - ATTEMPTS_PER_RECORDING + 1)]
        candidates = min(groups, key=lambda group: np.std([b-a for a,b in group]))
    if len(candidates) != ATTEMPTS_PER_RECORDING:
        raise ValueError(f"Не удалось выделить 10 попыток: найдено {len(candidates)}.")
    return [{"attempt": i, "start_s": max(start, left), "end_s": min(end, right + 0.5)}
            for i, (left, right) in enumerate(candidates, 1)]


def analyze(folder):
    sensors = read_sensors(folder)
    attempts = read_attempts(folder) if (Path(folder) / "attempts.csv").exists() else detect_attempts(sensors)
    model = TugModel.load()
    results = []

    for attempt in attempts:
        start = attempt["start_s"]
        end = attempt["end_s"]
        centers, X = model.windows(sensors, start, end)
        intervals = phase_intervals(centers, ordered_predict(model, X), start, end)
        if tuple(p["phase"] for p in intervals) != tuple(PHASES) or any(p["duration_s"] <= 0 for p in intervals):
            raise ValueError("Некорректная последовательность фаз TUG.")
        result = {
            "attempt": attempt["attempt"], **bounds_json(start, end),
            "intervals": intervals, "stats": {},
        }
        for interval in intervals:
            interval["stats"] = {}

        for sensor, table in sensors.items():
            time, values = sensor_signal(table, sensor, start, end)
            with_cv = sensor != "orientation"
            result["stats"][sensor] = calc_stats(values, with_cv)
            for interval in intervals:
                mask = (time >= interval["start_s"]) & (time < interval["end_s"])
                interval["stats"][sensor] = calc_stats(values[mask], with_cv)
        results.append(result)

    print(json.dumps({"attempts": results}, ensure_ascii=False, allow_nan=False))


def plot(folder, sensor):
    # PHP передаёт через stdin границы одной попытки, прочитанные из БД.
    attempt = json.load(sys.stdin)
    start = float(attempt["start_s"])
    end = float(attempt["end_s"])
    boundaries = [float(interval["start_s"]) for interval in attempt["intervals"]]
    if not np.isfinite([start, end, *boundaries]).all() or end <= start:
        raise ValueError("Проверьте границы попытки.")
    if any(not start <= boundary < end for boundary in boundaries):
        raise ValueError("Начало каждой фазы должно находиться внутри попытки.")
    time, values = sensor_signal(read_sensor(folder, sensor), sensor, start, end)
    if len(time) == 0:
        raise ValueError("На указанном отрезке нет отсчётов датчика.")

    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    title, units = FIGURES[sensor]
    fig, ax = plt.subplots(figsize=(9, 3.2))
    ax.plot(time - start, values, linewidth=1.1)
    for boundary in boundaries:
        ax.axvline(boundary - start, color="grey", linestyle="--", linewidth=0.9)
    ax.set(xlim=(0, end - start), title=title, xlabel="Время от начала попытки, с", ylabel=units)
    ax.grid(alpha=0.25)
    fig.tight_layout()
    fig.savefig(sys.stdout.buffer, format="png", dpi=150)
    plt.close(fig)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("analyze").add_argument("sensors", type=Path)
    plot_parser = commands.add_parser("plot")
    plot_parser.add_argument("sensors", type=Path)
    plot_parser.add_argument("sensor", choices=FIGURES)
    args = parser.parse_args()

    try:
        if args.command == "analyze":
            analyze(args.sensors)
        else:
            plot(args.sensors, args.sensor)
    except (OSError, ValueError, KeyError, TypeError) as error:
        parser.exit(2, f"Ошибка: {error}\n")


if __name__ == "__main__":
    main()
