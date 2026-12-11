@extends('errors.layout')
@section('code', '503')
@section('title', 'Back in a moment')
@section('message', 'The system is being updated. Punches from the terminal are kept and saved once it’s back. Please try again in a few minutes.')
@section('actions')
    <button type="button" class="btn btn-primary" onclick="location.reload()">Try again</button>
@endsection
