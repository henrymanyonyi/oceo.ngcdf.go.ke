@props(['model', 'id' => null, 'height' => '8rem'])
@use('App\Support\Ui')
{{--
    The memo's rich-text editor (resources/js/rich-text.js). `model` is the Livewire property that holds the HTML,
    sent with the next action (Save). Bold, italic, underline, a heading, lists, alignment, indentation, tables,
    undo and clear formatting; pasted formatting is kept but reduced to the same tags. The server cleans what it
    receives (App\Support\RichText::clean), so nothing here is trusted. Used inside <x-ui.field>.
--}}
@php
    $btn = 'inline-flex items-center justify-center w-7 h-7 rounded-md text-[12px] text-slate-600 hover:bg-white hover:text-emerald-700 hover:shadow-sm focus:outline-none focus:ring-2 focus:ring-emerald-500/30';
    $on = 'bg-white text-emerald-700 shadow-sm';
@endphp
<div x-data="richText(@js($model))" class="rounded-lg border border-gray-200 bg-gray-50 focus-within:bg-white focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-500/20 transition-all">
    <div class="flex flex-wrap items-center gap-0.5 px-1.5 py-1 border-b border-gray-200 bg-slate-50 rounded-t-lg" role="toolbar" aria-label="Formatting">
        <button type="button" @mousedown.prevent @click="run('bold')" class="{{ $btn }}" title="Bold" aria-label="Bold"><i class="fa-solid fa-bold"></i></button>
        <button type="button" @mousedown.prevent @click="run('italic')" class="{{ $btn }}" title="Italic" aria-label="Italic"><i class="fa-solid fa-italic"></i></button>
        <button type="button" @mousedown.prevent @click="run('underline')" class="{{ $btn }}" title="Underline" aria-label="Underline"><i class="fa-solid fa-underline"></i></button>
        <button type="button" @mousedown.prevent @click="toggleHeading()" :class="heading ? @js($on) : ''" class="{{ $btn }}" title="Heading" aria-label="Heading"><i class="fa-solid fa-heading"></i></button>
        <span class="w-px h-5 bg-slate-200 mx-1" aria-hidden="true"></span>
        <button type="button" @mousedown.prevent @click="run('insertUnorderedList')" class="{{ $btn }}" title="Bulleted list" aria-label="Bulleted list"><i class="fa-solid fa-list-ul"></i></button>
        <button type="button" @mousedown.prevent @click="run('insertOrderedList')" class="{{ $btn }}" title="Numbered list" aria-label="Numbered list"><i class="fa-solid fa-list-ol"></i></button>
        <button type="button" @mousedown.prevent @click="run('outdent')" class="{{ $btn }}" title="Decrease indent" aria-label="Decrease indent"><i class="fa-solid fa-outdent"></i></button>
        <button type="button" @mousedown.prevent @click="run('indent')" class="{{ $btn }}" title="Increase indent" aria-label="Increase indent"><i class="fa-solid fa-indent"></i></button>
        <span class="w-px h-5 bg-slate-200 mx-1" aria-hidden="true"></span>
        <button type="button" @mousedown.prevent @click="run('justifyLeft')" class="{{ $btn }}" title="Align left" aria-label="Align left"><i class="fa-solid fa-align-left"></i></button>
        <button type="button" @mousedown.prevent @click="run('justifyCenter')" class="{{ $btn }}" title="Centre" aria-label="Centre"><i class="fa-solid fa-align-center"></i></button>
        <button type="button" @mousedown.prevent @click="run('justifyRight')" class="{{ $btn }}" title="Align right" aria-label="Align right"><i class="fa-solid fa-align-right"></i></button>
        <button type="button" @mousedown.prevent @click="run('justifyFull')" class="{{ $btn }}" title="Justify" aria-label="Justify"><i class="fa-solid fa-align-justify"></i></button>
        <span class="w-px h-5 bg-slate-200 mx-1" aria-hidden="true"></span>
        <div class="relative">
            <button type="button" @mousedown.prevent @click="tableOpen = ! tableOpen" class="{{ $btn }}" title="Insert a table" aria-label="Insert a table"><i class="fa-solid fa-table"></i></button>
            <div x-show="tableOpen" x-cloak @click.outside="tableOpen = false" class="absolute left-0 top-8 z-20 w-44 rounded-lg border border-slate-200 bg-white p-3 shadow-lg space-y-2">
                <label class="flex items-center justify-between text-[12px] text-slate-600">Rows <input type="number" min="1" max="20" x-model="rows" class="w-16 rounded-md border border-gray-200 px-2 py-1 text-[12px]"></label>
                <label class="flex items-center justify-between text-[12px] text-slate-600">Columns <input type="number" min="1" max="8" x-model="cols" class="w-16 rounded-md border border-gray-200 px-2 py-1 text-[12px]"></label>
                <button type="button" @click="insertTable()" class="{{ Ui::BTN_PRIMARY }} w-full justify-center">Insert</button>
            </div>
        </div>
        <template x-if="inTable">
            <span class="inline-flex items-center gap-0.5">
                <button type="button" @mousedown.prevent @click="addRow()" class="{{ $btn }}" title="Add a row below" aria-label="Add a row below"><i class="fa-solid fa-grip-lines"></i></button>
                <button type="button" @mousedown.prevent @click="addColumn()" class="{{ $btn }}" title="Add a column after" aria-label="Add a column after"><i class="fa-solid fa-table-columns"></i></button>
                <button type="button" @mousedown.prevent @click="deleteTable()" class="{{ $btn }} !text-red-600" title="Delete the table" aria-label="Delete the table"><i class="fa-solid fa-trash-can"></i></button>
            </span>
        </template>
        <span class="w-px h-5 bg-slate-200 mx-1" aria-hidden="true"></span>
        <button type="button" @mousedown.prevent @click="run('removeFormat')" class="{{ $btn }}" title="Clear formatting" aria-label="Clear formatting"><i class="fa-solid fa-eraser"></i></button>
        <button type="button" @mousedown.prevent @click="run('undo')" class="{{ $btn }}" title="Undo" aria-label="Undo"><i class="fa-solid fa-rotate-left"></i></button>
        <button type="button" @mousedown.prevent @click="run('redo')" class="{{ $btn }}" title="Redo" aria-label="Redo"><i class="fa-solid fa-rotate-right"></i></button>
    </div>
    <div x-show="restored" x-cloak class="flex items-center justify-between gap-2 px-3 py-1 text-[11px] bg-amber-50 text-amber-800 border-b border-amber-200">
        <span>Your unsaved text was restored. Save the memo to keep it.</span>
        <button type="button" @click="discard()" class="underline font-semibold">Discard</button>
    </div>
    <div class="relative" wire:ignore>
        <div x-ref="editor" @if ($id) id="{{ $id }}" @endif contenteditable="true" role="textbox" aria-multiline="true"
            class="rt rt-editor px-3 py-2 text-sm text-slate-700 overflow-y-auto resize-y" style="min-height: {{ $height }}; max-height: 28rem;"
            @input="sync()" @blur="sync()" @keyup="refresh()" @mouseup="refresh()" @paste="paste($event)"></div>
    </div>
</div>
