<div class="modal fade" id="license-{{ $form }}" tabindex="-1" role="dialog" aria-labelledby="license-{{ $form }}-title" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ trans('button.cancel') }}"><span aria-hidden="true">&times;</span></button>
                <h2 class="modal-title" id="license-{{ $form }}-title">{{ $title }}</h2>
            </div>
            <form method="post" action="{{ $action }}">
                @csrf
                <div class="modal-body">
                    <div class="form-group{{ $errors->getBag($form)->has('note') ? ' has-error' : '' }}">
                        <label for="license-{{ $form }}-note">{{ trans('general.notes') }}</label>
                        <textarea class="form-control" id="license-{{ $form }}-note" name="note" rows="4" maxlength="10000" required>{{ $errors->getBag($form)->has('note') ? old('note') : '' }}</textarea>
                        @error('note', $form)
                            <span class="help-block" role="alert">{{ $message }}</span>
                        @enderror
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">{{ trans('button.cancel') }}</button>
                    <button type="submit" class="btn btn-primary">{{ trans('general.save') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
