<?php
function render_lista_spesa(array $row, bool $canEdit, bool $canDelete): void {
    $id = (int)($row['id'] ?? 0);
    $nome = htmlspecialchars($row['nome'] ?? '', ENT_QUOTES);
    $quantita = htmlspecialchars($row['quantita'] ?? '', ENT_QUOTES);
    $note = htmlspecialchars($row['note'] ?? '', ENT_QUOTES);
    $checked = !empty($row['checked']);
    $line = $checked ? ' text-decoration-line-through' : '';
    echo '<div class="d-flex align-items-center gap-2 py-2 border-bottom" data-id="' . $id . '">';
    if ($canEdit) echo '  <button type="button" class="btn btn-sm btn-outline-light flex-shrink-0 edit-btn" title="Modifica" aria-label="Modifica" data-id="' . $id . '" data-nome="' . $nome . '" data-quantita="' . $quantita . '" data-note="' . $note . '"><i class="bi bi-pencil" aria-hidden="true"></i></button>';
    if ($canDelete) echo '  <button type="button" class="btn btn-sm btn-outline-danger flex-shrink-0 delete-btn" title="Elimina" aria-label="Elimina" data-id="' . $id . '"><i class="bi bi-trash" aria-hidden="true"></i></button>';
    echo '  <div class="flex-grow-1' . $line . '">';
    echo        $nome;
    if ($quantita !== '') {
        echo ' <span class="badge bg-secondary ms-2">' . $quantita . '</span>';
    }
    if ($note !== '') {
        echo '<br><small class="text-muted">' . $note . '</small>';
    }
    echo '  </div>';
    echo '  <input type="checkbox" class="form-check-input flex-shrink-0" aria-label="Acquistato: ' . $nome . '" data-id="' . $id . '"' . ($checked ? ' checked' : '') . (!$canEdit ? ' disabled' : '') . '>';
    echo '</div>';
}
?>
