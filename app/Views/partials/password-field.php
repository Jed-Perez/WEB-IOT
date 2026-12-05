<div class="password-control">
    <label for="<?= e($id) ?>"><?= e($label) ?></label>
    <div class="password-field">
        <input class="form-control" id="<?= e($id) ?>" name="<?= e($id) ?>" type="password" autocomplete="<?= e($autocomplete ?? 'current-password') ?>" <?= !empty($required) ? 'required' : '' ?> <?= isset($minlength) ? 'minlength="' . (int) $minlength . '"' : '' ?> maxlength="72">
        <button class="password-toggle" type="button" data-password-toggle="<?= e($id) ?>" aria-controls="<?= e($id) ?>" aria-label="Show password" aria-pressed="false" hidden>Show</button>
    </div>
</div>
