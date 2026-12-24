<x-layout>
    <x-form name="contact" class="own">
        <div class="field"><input name="name" class="wide" placeholder="Your name" required></div>
        <input name="email" type="email">
        <select name="topic"><option value="">Topic</option><option value="appointment">Appointment</option><option value="question">Question</option></select>
        <textarea name="message"></textarea>
        <input name="privacy" type="checkbox" value="1">
        <x-block name="own_send" tag="button">Send it</x-block>
    </x-form>
</x-layout>
