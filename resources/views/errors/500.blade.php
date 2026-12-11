@extends('errors.layout')
@section('code', '500')
@section('title', 'Something went wrong')
@section('message', 'The server ran into a problem and couldn’t finish. It has been noted in the server log. Try again in a moment; if it keeps happening, tell your administrator what you were doing.')
@section('actions')
    <button type="button" class="btn btn-primary" onclick="location.reload()">Try again</button>
    <a href="{{ url('/') }}" class="btn btn-secondary">Go to Overview</a>
@endsection
