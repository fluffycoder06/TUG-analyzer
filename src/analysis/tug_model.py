"""Общая подготовка данных для обучения и прогноза."""

from pathlib import Path

import os
import joblib
import numpy as np
import pandas as pd
from sklearn.linear_model import LogisticRegression
from sklearn.pipeline import make_pipeline
from sklearn.preprocessing import StandardScaler


PHASES = (
    "GET_UP",
    "GO_FORWARD",
    "TURN_AROUND",
    "GO_BACK",
    "TURN_BEFORE_SIT_DOWN",
    "SIT_DOWN",
)
MARKERS = (*PHASES, "REST")
ATTEMPTS_PER_RECORDING = 10
MODEL_PATH = Path(os.environ.get("TUG_MODEL", Path(__file__).resolve().parent / "models" / "tug.joblib"))
SENSORS = {
    "accelerometer": ["x", "y", "z"],
    "gyroscope": ["x", "y", "z"],
    "orientation": ["yaw", "roll", "pitch"],
}


def read_sensor(folder, name):
    filename = f"{name}.csv"
    files = [file for file in Path(folder).iterdir()
             if file.is_file() and file.name.lower() == filename]
    if len(files) != 1:
        raise ValueError(f"В папке {folder} должен быть один файл {filename}.")
    columns = ["seconds_elapsed", *SENSORS[name]]
    table = pd.read_csv(files[0], usecols=columns)[columns].astype(float)
    time = table["seconds_elapsed"].to_numpy()
    if len(table) < 2 or not np.isfinite(table.to_numpy()).all():
        raise ValueError(f"{filename}: ожидаются числовые данные без пропусков.")
    if np.any(np.diff(time) <= 0):
        raise ValueError(f"{filename}: seconds_elapsed должен строго возрастать.")
    return table


def read_sensors(folder):
    return {name: read_sensor(folder, name) for name in SENSORS}


def make_windows(sensors, start, end, window_seconds=0.5, step_seconds=0.1):
    """Вернуть времена центров и матрицу признаков X."""
    if not np.isfinite([start, end]).all() or end <= start:
        raise ValueError("У попытки должны быть корректные начало и конец.")

    centers = np.arange(start + step_seconds / 2, end, step_seconds)
    centers = centers[centers < end]
    if len(centers) == 0:
        raise ValueError("Отрезок слишком короткий для анализа.")

    half = window_seconds / 2
    # Даже крайние окна используют только отсчёты внутри попытки.
    window_starts = np.maximum(start, centers - half)
    window_ends = np.minimum(end, centers + half)
    feature_blocks = []

    for name, axes in SENSORS.items():
        table = sensors[name]
        time = table["seconds_elapsed"].to_numpy()
        if start < time[0] or end > time[-1]:
            raise ValueError(f"{name}: попытка выходит за пределы записи.")

        values = table[axes].to_numpy()
        if name == "orientation":
            # По обе стороны скачка от +π к −π синус и косинус остаются близкими.
            values = np.column_stack([np.sin(values), np.cos(values)])
        else:
            magnitude = np.linalg.norm(values, axis=1)
            values = np.column_stack([values, magnitude])

        left = np.searchsorted(time, window_starts)
        right = np.searchsorted(time, window_ends)
        block = []
        for first, last in zip(left, right):
            samples = values[first:last]
            if len(samples) < 3:
                raise ValueError(f"{name}: в одном из окон меньше трёх отсчётов.")
            # Одна строка признаков для одного окна и одного датчика.
            block.append(np.r_[samples.mean(axis=0), samples.std(axis=0)])
        feature_blocks.append(np.array(block))

    # Объединяем признаки трёх датчиков по столбцам.
    return centers, np.column_stack(feature_blocks)


class TugModel:
    def __init__(self, window_seconds=0.5, step_seconds=0.1):
        self.window_seconds = window_seconds
        self.step_seconds = step_seconds
        self.pipeline = make_pipeline(StandardScaler(), LogisticRegression(max_iter=2000))

    def windows(self, sensors, start, end):
        return make_windows(sensors, start, end, self.window_seconds, self.step_seconds)

    def learn(self, X, y):
        self.pipeline.fit(X, y)

    def predict(self, X):
        return self.pipeline.predict(X)

    def save(self):
        MODEL_PATH.parent.mkdir(parents=True, exist_ok=True)
        joblib.dump((self.window_seconds, self.step_seconds, self.pipeline), MODEL_PATH)

    @classmethod
    def load(cls):
        window_seconds, step_seconds, pipeline = joblib.load(MODEL_PATH)
        model = cls(window_seconds, step_seconds)
        model.pipeline = pipeline
        return model
