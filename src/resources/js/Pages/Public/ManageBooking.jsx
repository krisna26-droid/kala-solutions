import React from 'react';
import BookingConfirmation from './BookingConfirmation';

/** C8.4: the guest's own booking, opened through a signed link. */
export default function ManageBooking(props) {
    return (
        <BookingConfirmation {...props} mode="manage">
            <p className="text-[11px] text-zinc-500 text-center">
                This page was opened with a personal link. Please do not share it. To change or cancel this booking, contact {props.property.name}.
            </p>
        </BookingConfirmation>
    );
}
