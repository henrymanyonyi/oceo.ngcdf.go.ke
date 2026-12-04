@use('App\Support\Ui')
@use('App\Support\Money')
@php $sel = Ui::CONTROL.' appearance-none pr-8'; $file = 'block w-full text-[13px] text-slate-600 file:mr-3 file:px-3 file:py-2 file:rounded-lg file:border-0 file:bg-emerald-50 file:text-emerald-700 file:font-semibold'; @endphp

<div class="space-y-4">
    @if ($done)
        <div class="{{ Ui::CARD }} p-8 text-center">
            <div class="w-14 h-14 rounded-2xl bg-emerald-50 flex items-center justify-center mx-auto mb-3"><i class="fa-solid fa-check text-2xl text-emerald-600"></i></div>
            <h1 class="text-xl font-bold text-slate-800">Submitted</h1>
            <p class="text-sm text-slate-600 mt-1">{{ $done }}</p>
        </div>
    @elseif (! $usable)
        <div class="{{ Ui::CARD }} p-8 text-center">
            <div class="w-14 h-14 rounded-2xl bg-slate-50 flex items-center justify-center mx-auto mb-3"><i class="fa-solid fa-link-slash text-2xl text-slate-300"></i></div>
            <h1 class="text-xl font-bold text-slate-800">This link is not available</h1>
            <p class="text-sm text-slate-500 mt-1">{{ $link?->isCompleted() ? 'The memo has been submitted to your Head of Department. If they return it to you, a new link will be sent.' : 'It may have expired or been withdrawn. Ask your Head of Department for a new one.' }}</p>
        </div>
    @elseif (! $verified)
        <div class="{{ Ui::CARD }} p-8 max-w-lg mx-auto">
            <div class="w-14 h-14 rounded-2xl bg-emerald-50 flex items-center justify-center mb-3"><i class="fa-solid fa-shield-halved text-2xl text-emerald-600"></i></div>
            <h1 class="text-xl font-bold text-slate-800">Confirm it is you</h1>
            <p class="text-sm text-slate-600 mt-1">The Head of {{ $link->department?->name ?? 'your department' }} has asked you to prepare an activity memo. To open it, we send a six-digit code to the email and mobile number HR holds for you.</p>
            @if ($codeSentTo !== [])
                <p class="text-[13px] text-emerald-700 mt-3"><i class="fa-solid fa-paper-plane mr-1"></i>Code sent to {{ implode(' and ', $codeSentTo) }}. It works for {{ \App\Services\DelegatedMemos::CODE_MINUTES }} minutes.</p>
                <form wire:submit="verify" class="mt-4 flex gap-2 items-start">
                    <x-ui.field label="Code" for="mr-code" error="code" class="flex-1"><input id="mr-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" wire:model="code" class="{{ Ui::CONTROL }} font-numeric tracking-widest"></x-ui.field>
                    <button type="submit" class="{{ Ui::BTN_PRIMARY }} mt-5" wire:loading.attr="disabled" wire:target="verify">Open the memo</button>
                </form>
                <button type="button" wire:click="sendCode" class="mt-3 text-[12px] font-semibold text-emerald-700 hover:underline">Send another code</button>
            @else
                @error('code')<p class="text-xs text-red-600 mt-3" role="alert">{{ $message }}</p>@enderror
                <button type="button" wire:click="sendCode" class="mt-4 {{ Ui::BTN_PRIMARY }}" wire:loading.attr="disabled" wire:target="sendCode"><i class="fa-solid fa-paper-plane text-xs"></i>Send me a code</button>
            @endif
        </div>
    @else
        @php $blocking = collect($issues)->where('blocking', true); @endphp
        <div>
            <h1 class="text-xl font-bold text-slate-800">{{ $memo ? $memo->reference.' · '.$memo->title : 'Prepare an activity memo' }}</h1>
            <p class="text-sm text-slate-500">For the Head of {{ $link->department?->name }}. Work down the page one step at a time; your work is saved as a draft as you go. Submit it to your Head of Department when it is ready. This link works until {{ $link->expires_at->format('d M Y') }}.</p>
            <div class="mt-3 px-4 py-3 rounded-lg bg-slate-50 border border-slate-200 text-[13px] text-slate-700" data-capacity="{{ $capacity->value }}">
                <p class="font-semibold"><i class="fa-solid fa-user-pen mr-1 text-emerald-600"></i>{{ $capacity->label() }}</p>
                <p class="text-[12px] text-slate-500 mt-0.5">{{ $capacity === \App\Enums\PreparationCapacity::ForOfficer ? 'This memo is your own activity. Complete it and sign it in your own name; your Head of Department then reviews it and sends it on.' : 'You are preparing this memo for the Head of '.($link->department?->name ?? 'your department').'. When you submit it you choose whether to sign it yourself or leave it for your Head to sign.' }}</p>
            </div>
            @if ($link->instructions)<div class="mt-3 px-4 py-3 rounded-lg bg-emerald-50 border border-emerald-200 text-[13px] text-emerald-900 whitespace-pre-line"><p class="font-semibold mb-0.5">From your Head of Department</p>{{ $link->instructions }}</div>@endif
            @if ($returned && $memo->status_reason)<div class="mt-3 px-4 py-3 rounded-lg bg-orange-50 border border-orange-200 text-[13px] text-orange-800 whitespace-pre-line" role="alert"><p class="font-semibold"><i class="fa-solid fa-reply mr-1"></i>Returned to you. Please change:</p>{{ $memo->status_reason }}</div>@endif
            @error('form')<div class="mt-3 px-4 py-3 rounded-lg bg-red-50 border border-red-200 text-[13px] text-red-700" role="alert">{{ $message }}</div>@enderror
        </div>

        @if (! $editable)
            <div class="px-4 py-3 rounded-lg bg-slate-100 border border-slate-200 text-slate-600 text-sm"><i class="fa-solid fa-lock mr-1"></i>This memo is {{ strtolower($memo->status->label()) }}. It can no longer be changed here.</div>
        @else
            <x-memo.builder :steps="$steps">
                <x-slot:rail>
                    @if ($memo)
                        <div class="{{ Ui::CARD }} p-4 space-y-3">
                            <p class="{{ Ui::MICRO }}">This memo so far</p>
                            <dl class="grid grid-cols-2 gap-3">
                                <div><dt class="text-[11px] text-slate-400">Days · nights</dt><dd class="text-[14px] font-bold text-slate-800 font-numeric">{{ $memo->days }} · {{ $memo->nights }}</dd></div>
                                <div><dt class="text-[11px] text-slate-400">Team</dt><dd class="text-[14px] font-bold text-slate-800 font-numeric">{{ $memo->participants->sum(fn ($p) => $p->people()) }}</dd></div>
                                <div class="col-span-2"><dt class="text-[11px] text-slate-400">Planned cost</dt><dd class="text-[16px] font-bold text-emerald-700 font-numeric"><span class="text-[10px] text-slate-400 mr-0.5">KES</span>{{ Money::format($memo->costs->sum(fn ($c) => Money::toCents($c->estimated_amount))) }}</dd></div>
                            </dl>
                            <a href="{{ route('memo-request.preview', $token) }}" target="_blank" onclick="this.href = this.href.split('?')[0] + '?t=' + Date.now()" rel="noopener" class="{{ Ui::BTN_TINT }} w-full justify-center"><i class="fa-solid fa-file-pdf text-[10px]"></i>Preview the memo</a>
                        </div>
                    @else
                        <p class="px-1 text-[12px] text-slate-400 leading-relaxed"><i class="fa-solid fa-circle-info mr-1"></i>Steps 3 to 5 open once you save the draft in step 2.</p>
                    @endif
                </x-slot:rail>

                <form wire:submit="save" class="flex flex-col gap-10" x-data @input.debounce.1500ms="$wire.autosave()" @change.debounce.1500ms="$wire.autosave()" @visibilitychange.window="document.hidden && $wire.autosave()">
                    <x-memo.step id="step-details" number="1" title="About the activity" line="What the activity is and why it is needed. This is the body of the memo; the fields marked * are needed." :done="$aboutDone">
                        <x-ui.card title="The activity" icon="fa-clipboard-list" padded>
                            @include('livewire.activities.partials.form-about')
                        </x-ui.card>
                        <x-ui.card title="From and prepared by" icon="fa-signature" padded>
                            <p class="text-[12px] text-slate-500 mb-3">Filled in from your request; change them if they are not right. The person who prepares the memo and the person who signs it are not always the same, so they are separate.</p>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <x-ui.field label="FROM" for="mr-from" error="memo_from" required hint="The originating person, office or department, as it should read on the memo.">
                                    <input id="mr-from" type="text" wire:model="memo_from" maxlength="255" class="{{ Ui::CONTROL }}" placeholder="e.g. Manager, Information Communication Technology">
                                </x-ui.field>
                                <x-ui.field label="PREPARED BY" for="mr-prep" error="memo_prepared_by" required hint="The person responsible for preparing the memo.">
                                    <input id="mr-prep" type="text" wire:model="memo_prepared_by" maxlength="255" class="{{ Ui::CONTROL }}" placeholder="e.g. Jane Wanjiru">
                                </x-ui.field>
                            </div>
                            <div class="mt-4 border-t border-slate-100 pt-4">
                                <p class="{{ Ui::MICRO }} mb-2">Memo number (REF NO)</p>
                                <div class="flex flex-col gap-2 text-[13px] text-slate-700">
                                    <label class="flex items-start gap-2"><input type="radio" wire:model.live="reference_mode" value="system" class="mt-1"><span><span class="font-semibold">Let the system give it</span><span class="block text-[11px] text-slate-400">The department's next number for the financial year, e.g. NG-CDF BOARD/ICT/2026-27/001, given when the memo is formally submitted.</span></span></label>
                                    <label class="flex items-start gap-2"><input type="radio" wire:model.live="reference_mode" value="own" class="mt-1"><span><span class="font-semibold">I will type it</span><span class="block text-[11px] text-slate-400">Any number you want printed on the memo.</span></span></label>
                                </div>
                                @if ($reference_mode === 'own')
                                    <x-ui.field label="MEMO NUMBER" for="mr-ref" error="source_reference" required class="mt-3">
                                        <input id="mr-ref" type="text" wire:model="source_reference" maxlength="100" class="{{ Ui::CONTROL }}" placeholder="e.g. NG-CDF BOARD/ICT/2026-27/014">
                                    </x-ui.field>
                                @endif
                            </div>
                        </x-ui.card>
                        @unless ($aboutDone)
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50/60 px-4 py-3">
                                <p class="text-[12px] text-emerald-900"><i class="fa-solid fa-circle-info mr-1.5"></i>Fill in the fields marked * to go on to step 2.</p>
                                <button type="button" wire:click="continueToDates" wire:loading.attr="disabled" wire:target="continueToDates" class="{{ Ui::BTN_PRIMARY }}">Continue to step 2<i class="fa-solid fa-arrow-down text-xs"></i></button>
                            </div>
                        @endunless
                    </x-memo.step>

                    <x-memo.step id="step-dates" number="2" title="Dates, venue and budget" line="When and where the activity takes place, and your estimate of what it costs." :done="(bool) $memo" :locked="! $aboutDone">
                        @if (! $aboutDone)
                            <x-memo.step-locked message="Opens when the required fields in step 1 are filled in." />
                        @else
                            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 items-start">
                                <x-ui.card title="Dates" icon="fa-calendar" padded>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <x-ui.field label="Planned start date" for="mr-sd" error="start_date" required><input id="mr-sd" type="date" wire:model.live="start_date" min="{{ today()->toDateString() }}" class="{{ Ui::CONTROL }}"></x-ui.field>
                                        <x-ui.field label="Expected completion date" for="mr-ed" error="end_date" required><input id="mr-ed" type="date" wire:model.live="end_date" min="{{ $start_date ?: today()->toDateString() }}" class="{{ Ui::CONTROL }}"></x-ui.field>
                                        <div class="sm:col-span-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2.5" aria-live="polite">
                                            <p class="{{ Ui::MICRO }}">Total days · total nights</p>
                                            @if ($period)
                                                <p class="text-[13px] font-bold text-emerald-800 font-numeric">{{ $period->days }} {{ Str::plural('day', $period->days) }} · {{ $period->nights() }} {{ Str::plural('night', $period->nights()) }}</p>
                                                <p class="text-[11px] text-emerald-700">{{ $period->departure() ? 'Nights include the departure night, '.Ui::date($period->departure()).'.' : 'Same-day activity: no night away.' }}</p>
                                            @else
                                                <p class="text-[13px] text-slate-500">Choose both dates.</p>
                                            @endif
                                            <span wire:loading wire:target="end_date,start_date" class="text-[11px] text-slate-400">Recalculating…</span>
                                        </div>
                                    </div>
                                </x-ui.card>
                                <x-ui.card title="Venue and location" icon="fa-location-dot" padded>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <label class="flex items-center gap-2 text-[13px] text-slate-700 sm:col-span-2"><input type="checkbox" wire:model.live="international" class="rounded border-slate-300 text-emerald-600"> International venue (outside Kenya): type the country and venue</label>
                                        @if (! $international)
                                        <x-ui.field label="County" for="mr-co" error="county_id" required hint="Where the activity takes place."><select id="mr-co" wire:model.live="county_id" class="{{ $sel }}"><option value="">Choose…</option>@foreach ($counties as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></x-ui.field>
                                        <x-ui.field label="Constituency" for="mr-k" error="constituency_id" required><select id="mr-k" wire:model="constituency_id" class="{{ $sel }}" @disabled($constituencies->isEmpty())><option value="">{{ $county_id ? 'Any' : 'County first' }}</option>@foreach ($constituencies as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></x-ui.field>
                                        @else
                                        <x-ui.field label="Country" for="mr-country" error="country" required><input id="mr-country" type="text" wire:model="country" maxlength="100" class="{{ Ui::CONTROL }}" placeholder="e.g. Rwanda"></x-ui.field>
                                        @endif
                                        <x-ui.field label="Venue" for="mr-v" error="venue" required class="sm:col-span-2"><input id="mr-v" type="text" wire:model="venue" maxlength="255" class="{{ Ui::CONTROL }}" placeholder="e.g. NGCDF Board headquarters"></x-ui.field>
                                    </div>
                                </x-ui.card>
                            </div>
                        @endif
                    </x-memo.step>

                    @if ($aboutDone)
                        <div class="sticky bottom-0 z-10 -mx-1 px-1 pb-1">
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white/95 backdrop-blur px-4 py-3 shadow-lg shadow-slate-900/5 sm:ml-11">
                                <p class="text-[12px] text-slate-500" aria-live="polite">
                                    <span wire:dirty class="text-amber-700"><i class="fa-solid fa-circle text-[7px] mr-1.5 align-middle"></i>Unsaved changes</span>
                                    <span wire:dirty.remove>
                                        @if ($memo)<i class="fa-solid fa-cloud-arrow-up text-emerald-600 mr-1.5"></i>Draft {{ $memo->reference }} · saved
                                        @else<i class="fa-solid fa-circle-info text-slate-400 mr-1.5"></i>Save the draft to add the team and costs.
                                        @endif
                                    </span>
                                </p>
                                <button type="submit" class="{{ Ui::BTN_PRIMARY }}" wire:loading.attr="disabled" wire:target="save"><i class="fa-solid fa-floppy-disk text-xs"></i><span wire:loading.remove wire:target="save">{{ $memo ? 'Save changes' : 'Save draft and continue' }}</span><span wire:loading wire:target="save">Saving…</span></button>
                            </div>
                        </div>
                    @endif
                </form>

                <x-memo.step id="step-team" number="3" title="Team" line="The officers taking part. Allowances (DSA) are worked out from each officer's job grade and nights away." :done="$steps[2]['done']" :locked="! $memo">
                    @if (! $memo)
                        <x-memo.step-locked />
                    @else
                        <x-ui.card title="Team" icon="fa-users" :count="$memo->participants->count()">
                            @if ($memo->participants->isNotEmpty())
                                <ul class="divide-y divide-slate-100 border-b border-slate-100">
                                    @foreach ($memo->participants as $p)
                                        <li class="px-5 py-3 flex items-center gap-3 text-[13px]" wire:key="mp-{{ $p->id }}">
                                            <span class="w-8 h-8 rounded-full bg-emerald-50 text-emerald-700 flex items-center justify-center text-[11px] font-bold shrink-0">{{ Str::of($p->displayName())->explode(' ')->take(2)->map(fn ($w) => Str::substr($w, 0, 1))->implode('') }}</span>
                                            <span class="flex-1 min-w-0"><span class="block font-semibold text-slate-700">{{ $p->displayName() }}</span><span class="block text-[11px] text-slate-400">{{ $p->roleLabel() }}{{ $p->is_external ? ' · External'.($p->external_organisation ? ' · '.$p->external_organisation : '') : ($p->isGroup() ? ' · Group of '.$p->headcount.($p->isInternationalRate() ? ', international rate' : ($p->isUnpaidGroup() ? ', no pay' : ', scale '.$p->job_grade)) : ($p->staff?->department ? ' · '.$p->staff->department->name : '')) }}</span></span>
                                            <button type="button" wire:click="removeParticipant({{ $p->id }})" class="{{ Ui::BTN_ICON_DANGER }}" aria-label="Remove {{ $p->displayName() }}"><i class="fa-solid fa-xmark text-xs"></i></button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            <div class="p-5 {{ $memo->participants->isNotEmpty() ? 'bg-slate-50/50' : '' }}">
                                <p class="text-[12px] font-semibold text-slate-600 mb-3">{{ $memo->participants->isEmpty() ? 'Add the officers taking part' : 'Add more officers' }}</p>
                                <div class="flex flex-col sm:flex-row gap-2">
                                    <div class="relative flex items-center flex-1">
                                        <i class="fa-solid fa-magnifying-glass absolute left-3 text-gray-400 text-xs pointer-events-none"></i>
                                        <input type="search" wire:model.live.debounce.300ms="staffSearch" class="{{ Ui::CONTROL }} pl-9" placeholder="Search the staff list by name or PF number…" aria-label="Search staff">
                                    </div>
                                    <div class="flex flex-col sm:flex-row gap-2 shrink-0" x-data="{ role: $wire.entangle('role') }">
                                        <select x-model="role" class="{{ $sel }} sm:w-40" aria-label="Role">@foreach ($roles as $r)<option value="{{ $r->value }}">{{ $r->label() }}</option>@endforeach</select>
                                        <input x-show="role === 'other'" x-cloak type="text" wire:model="roleOther" maxlength="100" class="{{ Ui::CONTROL }} sm:w-40" placeholder="Specify the role" aria-label="Specify the role">
                                    </div>
                                    <button type="button" wire:click="addOfficers" class="{{ Ui::BTN_PRIMARY }}" wire:loading.attr="disabled" wire:target="addOfficers"><i class="fa-solid fa-user-plus text-xs"></i>Add to team</button>
                                </div>
                                @error('picked')<p class="text-xs text-red-600 mt-1" role="alert">{{ $message }}</p>@enderror
                                @error('roleOther')<p class="text-xs text-red-600 mt-1" role="alert">{{ $message }}</p>@enderror
                                <x-memo.rate-scope :scope="$rateScope" id="add-intl" class="mt-3" local="Each officer is paid the DSA rate of their job grade (as now)." />
                                @if ($matches->isNotEmpty())
                                    <ul class="mt-2 max-h-56 overflow-y-auto border border-slate-200 rounded-lg divide-y divide-slate-100 bg-white">
                                        @foreach ($matches as $s)
                                            <li wire:key="ms-{{ $s->id }}"><label class="flex items-center gap-3 px-3 py-2 text-[13px] cursor-pointer hover:bg-emerald-50">
                                                <input type="checkbox" value="{{ $s->id }}" wire:model="picked" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                                <span><span class="font-semibold text-slate-700">{{ $s->name }}</span> <span class="text-slate-400">· {{ $s->designation?->name ?? 'No designation' }} · {{ $s->department?->name ?? 'No department' }}</span></span>
                                            </label></li>
                                        @endforeach
                                    </ul>
                                @endif
                                <div class="flex flex-wrap items-center gap-2 mt-3 pt-3 border-t border-slate-100">
                                    <span class="text-[12px] text-slate-500">Not on the staff list?</span>
                                    <button type="button" wire:click="openExternal" class="{{ Ui::BTN_TINT }}"><i class="fa-solid fa-user-tie text-[9px]"></i>Add an external participant</button>
                                    <button type="button" wire:click="$set('showGroup', true)" class="{{ Ui::BTN_TINT }}"><i class="fa-solid fa-people-group text-[9px]"></i>Add a group by number</button>
                                </div>
                                @foreach ($warnings as $w)<p class="text-[12px] text-amber-700 mt-1"><i class="fa-solid fa-triangle-exclamation mr-1"></i>{{ $w }}</p>@endforeach
                                <p class="text-[11px] text-slate-400 mt-2">An officer already on another approved activity on these days cannot be added.</p>
                            </div>
                        </x-ui.card>
                    @endif
                </x-memo.step>

                <x-memo.step id="step-costs" number="4" title="Costs" line="Travel, venue, meals and other costs. Allowances (DSA) appear here by themselves." :done="$steps[3]['done']" :locked="! $memo">
                    @if (! $memo)
                        <x-memo.step-locked />
                    @else
                        <x-ui.card title="Planned costs" icon="fa-coins" :count="'KES '.Money::format($memo->costs->sum(fn ($c) => Money::toCents($c->estimated_amount)))">
                            @if ($memo->costs->isNotEmpty())
                                <ul class="divide-y divide-slate-100 border-b border-slate-100">
                                    @foreach ($memo->costs as $c)
                                        <li class="px-5 py-3 flex items-center justify-between gap-3 text-[13px]" wire:key="mc-{{ $c->id }}">
                                            <span class="min-w-0"><span class="font-semibold text-slate-700">{{ $c->category?->name }}</span>@if ($c->is_computed)<x-ui.badge classes="bg-emerald-50 text-emerald-700" class="ml-1">Calculated</x-ui.badge>@endif
                                                <span class="block text-[11px] text-slate-400">{{ $c->participant?->displayName() ?? 'Whole activity' }}{{ $c->description ? ' · '.$c->description : '' }}{{ $c->calculationLabel() ? ' · '.$c->calculationLabel() : '' }}</span></span>
                                            <span class="flex items-center gap-2 shrink-0"><x-ui.money :value="Money::toCents($c->estimated_amount)" />@unless ($c->is_computed)<button type="button" wire:click="removeCost({{ $c->id }})" class="{{ Ui::BTN_ICON_DANGER }}" aria-label="Remove cost line"><i class="fa-solid fa-xmark text-xs"></i></button>@endunless</span>
                                        </li>
                                    @endforeach
                                    <li class="px-5 py-3 flex justify-between text-[13px] font-semibold bg-slate-50"><span>Total</span><x-ui.money :value="$memo->costs->sum(fn ($c) => Money::toCents($c->estimated_amount))" /></li>
                                </ul>
                            @endif
                            <div class="p-5 {{ $memo->costs->isNotEmpty() ? 'bg-slate-50/50' : '' }}">
                                <p class="text-[12px] font-semibold text-slate-600 mb-3">Add a cost line</p>
                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-start">
                                    <x-ui.field label="Cost type" for="mc-c" error="costCategory" required><select id="mc-c" wire:model="costCategory" class="{{ $sel }}"><option value="">Choose…</option>@foreach ($costCategories as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></x-ui.field>
                                    <x-ui.field label="For" for="mc-p" error="costParticipant"><select id="mc-p" wire:model="costParticipant" class="{{ $sel }}"><option value="">The whole activity</option>@foreach ($memo->participants as $p)<option value="{{ $p->id }}">{{ $p->displayName() }}</option>@endforeach</select></x-ui.field>
                                    <x-ui.field label="Description" for="mc-d" error="costDescription"><input id="mc-d" type="text" wire:model="costDescription" maxlength="255" class="{{ Ui::CONTROL }}"></x-ui.field>
                                </div>
                                <x-memo.cost-method class="mt-3" :headcount="$memo->staff_count + $memo->external_count" :days="(int) $memo->days" />
                                <div class="flex justify-end mt-3"><button type="button" wire:click="addCost" class="{{ Ui::BTN_PRIMARY }}" wire:loading.attr="disabled" wire:target="addCost"><i class="fa-solid fa-plus text-xs"></i>Add cost line</button></div>
                            </div>
                        </x-ui.card>
                    @endif
                </x-memo.step>

                <x-memo.step id="step-review" number="5" title="Check and submit" line="Check what is still needed, attach any supporting document, preview the memo and send it to your Head of Department." :done="$steps[4]['done']" :locked="! $memo">
                    @if (! $memo)
                        <x-memo.step-locked />
                    @else
                        <div class="grid grid-cols-1 lg:grid-cols-5 gap-4">
                            <x-ui.card :title="$blocking->isEmpty() ? 'Ready to submit' : 'Before you submit'" icon="{{ $blocking->isEmpty() ? 'fa-circle-check' : 'fa-list-check' }}" class="lg:col-span-3" padded>
                                @if ($issues === [])
                                    <p class="text-[13px] text-emerald-700"><i class="fa-solid fa-circle-check mr-1"></i>Nothing is missing. Preview the memo, then submit it.</p>
                                @else
                                    <ul class="space-y-2">
                                        @foreach ($issues as $issue)
                                            <li class="flex items-start gap-2 text-[13px] {{ $issue['blocking'] ? 'text-red-700' : 'text-amber-700' }}"><i class="fa-solid {{ $issue['blocking'] ? 'fa-circle-xmark' : 'fa-triangle-exclamation' }} mt-0.5"></i><span>{{ $issue['message'] }}@if ($issue['blocking'])<span class="text-[10px] font-bold uppercase tracking-wide ml-1.5">Needed</span>@endif</span></li>
                                        @endforeach
                                    </ul>
                                @endif
                                <p class="text-[12px] text-slate-500 mt-4 pt-4 border-t border-slate-100">The system writes the memo in the Board's format from what you entered.</p>
                                <x-memo.computation :activity="$memo" />
                            </x-ui.card>
                            <x-ui.card title="Supporting documents" icon="fa-paperclip" :count="$memo->documents->count()" class="lg:col-span-2" padded>
                                <div class="space-y-1.5 mb-3">
                                    @forelse ($memo->documents as $d)
                                        <p class="flex items-center gap-2 px-3 py-2 border border-slate-100 rounded-lg text-[13px] text-slate-700" wire:key="doc-{{ $d->id }}"><i class="fa-solid fa-file text-emerald-600"></i><span class="truncate flex-1">{{ $d->original_name }}</span>@if ($d->submission_link_id)<button type="button" wire:click="removeDocument({{ $d->id }})" wire:loading.attr="disabled" wire:target="removeDocument" class="{{ Ui::BTN_ICON_DANGER }}" title="Remove this attachment" aria-label="Remove {{ $d->original_name }}"><i class="fa-solid fa-trash text-xs"></i></button>@endif</p>
                                    @empty
                                        <p class="text-[12px] text-slate-400">Optional, for example an invitation letter.</p>
                                    @endforelse
                                </div>
                                <x-ui.field label="Attach a document" for="md-f" error="document" hint="PDF, Word, Excel or image, up to 10 MB."><input id="md-f" type="file" wire:model="document" accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png" class="{{ $file }}"><div wire:loading wire:target="document" class="text-[11px] text-slate-400 mt-1">Uploading…</div></x-ui.field>
                            </x-ui.card>
                        </div>

                        <div class="rounded-xl border {{ $blocking->isEmpty() ? 'border-emerald-200 bg-gradient-to-r from-emerald-50 to-white' : 'border-slate-200 bg-white' }} px-5 py-4">
                            @if ($confirmSubmit)
                                @php $choosesSigner = $capacity->officerChoosesSigner(); $signsHere = ! $choosesSigner || $signer === 'officer'; @endphp
                                <p class="text-[14px] font-bold text-slate-800">Submit it to your Head of Department?</p>
                                <p class="text-[12px] text-slate-500">You cannot change it after this unless they return it to you.</p>
                                @if ($choosesSigner)
                                    <fieldset class="mt-3 space-y-2" aria-label="Who signs the memo">
                                        <legend class="text-[13px] font-semibold text-slate-700 mb-1">Who signs the memo?</legend>
                                        <label class="flex items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-[13px] text-slate-700 cursor-pointer"><input type="radio" wire:model.live="signer" value="officer" class="mt-0.5 text-emerald-600 focus:ring-emerald-500"><span>I sign it, as its preparer<span class="block text-[11px] text-slate-500">It carries your name, on behalf of your Head of Department. You confirm with a code sent to you.</span></span></label>
                                        <label class="flex items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-[13px] text-slate-700 cursor-pointer"><input type="radio" wire:model.live="signer" value="hod" class="mt-0.5 text-emerald-600 focus:ring-emerald-500"><span>My Head of Department signs it<span class="block text-[11px] text-slate-500">It goes to them to sign when they send it on. It will say you prepared it.</span></span></label>
                                        @error('signer')<p class="text-xs text-red-600" role="alert">{{ $message }}</p>@enderror
                                    </fieldset>
                                @else
                                    <p class="text-[12px] text-slate-600 mt-2">This memo is your own activity, so you sign it in your own name. You confirm with a code sent to you.</p>
                                @endif
                                @if ($signsHere)
                                    <div class="mt-3 space-y-2">
                                        <div class="flex flex-wrap items-end gap-2">
                                            <x-ui.field label="Signing code" for="mr-sign-code" error="signCode" class="w-44"><input id="mr-sign-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" wire:model="signCode" class="{{ Ui::CONTROL }} font-numeric tracking-widest"></x-ui.field>
                                            <button type="button" wire:click="sendSigningCode" class="{{ Ui::BTN_NEUTRAL }}" wire:loading.attr="disabled" wire:target="sendSigningCode"><i class="fa-solid fa-paper-plane text-xs"></i>{{ $signCodeSentTo === [] ? 'Send me a code' : 'Send another code' }}</button>
                                        </div>
                                        @if ($signCodeSentTo !== [])<p class="text-[12px] text-emerald-700"><i class="fa-solid fa-paper-plane mr-1"></i>Code sent to {{ implode(' and ', $signCodeSentTo) }}.</p>@endif
                                    </div>
                                @endif
                                <div class="flex flex-wrap gap-2 mt-3">
                                    <button type="button" wire:click="$set('confirmSubmit', false)" class="{{ Ui::BTN_NEUTRAL }}">Not yet</button>
                                    <button type="button" wire:click="submit" class="{{ Ui::BTN_PRIMARY }}" wire:loading.attr="disabled" wire:target="submit"><i class="fa-solid fa-paper-plane text-xs"></i>{{ $signsHere ? 'Sign and submit' : 'Submit' }} to the Head of Department</button>
                                </div>
                            @else
                                <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                                    <div class="flex-1 min-w-0">
                                        <p class="text-[14px] font-bold text-slate-800">{{ $blocking->isEmpty() ? 'Everything needed is in place.' : $blocking->count().' '.Str::plural('item', $blocking->count()).' still needed before you can submit.' }}</p>
                                        <p class="text-[12px] text-slate-500">Your Head of Department reviews it and sends it on, returns it to you with comments, or declines it.</p>
                                    </div>
                                    <a href="{{ route('memo-request.preview', $token) }}" target="_blank" onclick="this.href = this.href.split('?')[0] + '?t=' + Date.now()" rel="noopener" class="{{ Ui::BTN_NEUTRAL }}"><i class="fa-solid fa-file-pdf text-xs text-red-600"></i>Preview the memo</a>
                                    <button type="button" wire:click="$set('confirmSubmit', true)" class="{{ Ui::BTN_PRIMARY }}" @disabled($blocking->isNotEmpty())><i class="fa-solid fa-paper-plane text-xs"></i>Submit to the Head of Department</button>
                                </div>
                            @endif
                        </div>
                    @endif
                </x-memo.step>
            </x-memo.builder>
        @endif
    @endif
    {{-- A group by number, without names --}}
    @if ($memo)
        <x-ui.modal show="showGroup" :open="$showGroup" size="slim" icon="fa-people-group" title="Add a group by number" subtitle="Officers who take part without being named, for example 10 Fund Account Managers. DSA is their scale's rate for each of them.">
            <x-ui.field label="Who they are" for="gr-l" error="groupLabel" required><input id="gr-l" type="text" wire:model="groupLabel" maxlength="255" class="{{ Ui::CONTROL }}" placeholder="e.g. Fund Account Managers (FAMs)"></x-ui.field>
            <x-ui.field label="Number" for="gr-n" error="groupCount" required class="sm:w-40"><input id="gr-n" type="number" min="1" max="500" wire:model="groupCount" class="{{ Ui::CONTROL }} font-numeric" placeholder="10"></x-ui.field>
            <x-memo.rate-scope :scope="$rateScope" id="gr-intl" local="The DSA scale of the group, or no pay.">
                <x-ui.field label="DSA scale" for="gr-g" error="groupGrade" required hint="Choose No pay for a group that takes part without DSA."><select id="gr-g" wire:model="groupGrade" class="{{ $sel }}"><option value="">Choose…</option><option value="NONE">No pay (no DSA)</option>@foreach ($grades as $g)<option value="{{ $g }}">{{ $g === 'INTERN' ? 'INTERN (attachees)' : 'Scale '.$g }}</option>@endforeach</select></x-ui.field>
            </x-memo.rate-scope>
            <x-memo.role-select id="gr-r" />
            <p class="text-[12px] text-slate-500">Nobody is named, so availability and field days are not checked for them.</p>
            <x-slot:footer>
                <button type="button" wire:click="$set('showGroup', false)" class="{{ Ui::BTN_NEUTRAL }}">Cancel</button>
                <button type="button" wire:click="addGroup" wire:loading.attr="disabled" wire:target="addGroup" class="{{ Ui::BTN_PRIMARY }}"><i class="fa-solid fa-people-group text-xs"></i>Add</button>
            </x-slot:footer>
        </x-ui.modal>

        {{-- An external participant --}}
        <x-ui.modal show="showExternal" :open="$showExternal" size="medium" icon="fa-user-tie" title="Add an external participant" subtitle="Someone who is not NG-CDF Board staff, such as an invited representative or a consultant.">
            <x-memo.external-fields :activity="$memo" :categories="$externalCategories" :grades="$grades" :rateUnits="$rateUnits" :dsaUnit="$dsaUnit" />
            <x-slot:footer>
                <button type="button" wire:click="$set('showExternal', false)" class="{{ Ui::BTN_NEUTRAL }}">Cancel</button>
                <button type="button" wire:click="addExternal" wire:loading.attr="disabled" wire:target="addExternal" class="{{ Ui::BTN_PRIMARY }}"><i class="fa-solid fa-floppy-disk text-xs"></i>Add</button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
