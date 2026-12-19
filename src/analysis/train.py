"""Обучение модели на размеченных попытках. Запускается отдельно от сайта."""

import argparse
from pathlib import Path

import numpy as np
import pandas as pd
from sklearn.metrics import classification_report
from sklearn.model_selection import LeaveOneGroupOut, cross_val_predict

from tug_model import ATTEMPTS_PER_RECORDING, MARKERS, MODEL_PATH, PHASES, TugModel, read_sensors


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("labels", help="CSV с ручной разметкой")
    parser.add_argument("--storage", type=Path, help="Общая папка с распакованными архивами")
    args = parser.parse_args()

    labels_path = Path(args.labels)
    storage = (args.storage or labels_path.parent).resolve()
    labels = pd.read_csv(labels_path, dtype={"folder": str, "participant": str})
    if labels.empty:
        raise ValueError("В CSV нет размеченных попыток.")
    if labels[["folder", "participant", "attempt"]].isna().any().any():
        raise ValueError("Для каждой попытки заполните folder, participant и attempt.")
    labels["folder"] = labels["folder"].str.strip()
    labels["participant"] = labels["participant"].str.strip()
    if labels[["folder", "participant"]].eq("").any().any():
        raise ValueError("folder и participant не должны быть пустыми.")
    numbers = pd.to_numeric(labels["attempt"], errors="coerce")
    if not numbers.isin(range(1, ATTEMPTS_PER_RECORDING + 1)).all():
        raise ValueError(f"Номер попытки должен быть целым от 1 до {ATTEMPTS_PER_RECORDING}.")
    labels["attempt"] = numbers.astype(int)

    # Сравниваем реальные пути, чтобы archive_01 и ./archive_01 были одним архивом.
    labels["folder"] = labels["folder"].map(lambda folder: (storage / folder).resolve())
    if any(not folder.is_relative_to(storage) for folder in labels["folder"]):
        raise ValueError("Папки архивов должны находиться внутри storage.")
    if labels.duplicated(["folder", "attempt"]).any():
        raise ValueError("Номер попытки должен быть уникальным внутри записи.")
    model = TugModel()

    all_X = []
    all_y = []
    trial_groups = []
    participant_groups = []
    # Читаем каждый комплект датчиков один раз, даже если попыток несколько.
    for folder, attempts in labels.groupby("folder", sort=False):
        if attempts["participant"].nunique() != 1:
            raise ValueError(f"{folder.name}: один архив должен содержать одного добровольца.")
        sensors = read_sensors(folder)
        previous_end = -np.inf
        for row in attempts.sort_values("GET_UP").to_dict("records"):
            boundaries = np.array([row[name] for name in MARKERS], dtype=float)
            if not np.isfinite(boundaries).all() or np.any(np.diff(boundaries) <= 0):
                raise ValueError(f"Границы попытки {row['attempt']} должны возрастать.")
            if boundaries[0] < previous_end:
                raise ValueError(f"Попытка {row['attempt']} пересекается с предыдущей.")
            previous_end = boundaries[-1]
            centers, X = model.windows(sensors, boundaries[0], boundaries[-1])

            # Метка окна — фаза, в которую попадает его центр.
            # digitize переводит время центра в индекс от 0 до 5.
            phase_indices = np.digitize(centers, boundaries[1:-1])
            y = np.array(PHASES)[phase_indices]
            all_X.append(X)
            all_y.append(y)
            trial_groups.extend([len(all_X)] * len(y))
            participant_groups.extend([row["participant"]] * len(y))

    X = np.vstack(all_X)
    y = np.concatenate(all_y)
    if set(y) != set(PHASES):
        raise ValueError("Не все шесть фаз попали в окна. Проверьте разметку.")
    people = len(set(participant_groups))
    print(f"Добровольцев: {people}. Попыток: {len(all_X)}. Окон: {len(y)}.")

    if len(all_X) > 1:
        if people > 1:
            groups = participant_groups
            print("Проверка с исключением одного добровольца за раз.")
        else:
            groups = trial_groups
            print("Проверка с исключением одной попытки того же добровольца за раз.")
        predictions = cross_val_predict(
            model.pipeline, X, y, cv=LeaveOneGroupOut(), groups=groups
        )
        print(classification_report(y, predictions, labels=PHASES, zero_division=0))

    # После проверки учим итоговую модель на всей ручной разметке.
    model.learn(X, y)
    model.save()
    print(f"Модель сохранена в {MODEL_PATH}")


if __name__ == "__main__":
    main()
