@extends('errors.layout')
@section('code', '401')
@section('title', 'Please sign in')
@section('message', 'You need to be signed in to see this page.')
@section('actions')
    <a href="{{ url('/login') }}" class="btn btn-primary">Sign in</a>
@endsection
